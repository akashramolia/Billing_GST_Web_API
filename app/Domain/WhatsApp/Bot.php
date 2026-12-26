<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp;

use App\Domain\Accounting\LedgerBalances;
use App\Domain\Accounting\PostingEngine;
use App\Enums\BillRefType;
use App\Enums\PartyType;
use App\Enums\VoucherStatus;
use App\Enums\VoucherType;
use App\Models\BillReference;
use App\Models\Company;
use App\Models\Ledger;
use App\Models\Voucher;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppSetting;
use App\Support\Money;
use App\Support\Tenancy\CurrentCompany;

/**
 * Chat replies (module 33). A customer writes first, which opens Meta's 24-hour window, and gets free replies
 * (service messages, no template needed): BILL = latest bill PDF, BALANCE = amount due with pay links,
 * LEDGER = statement PDF of this year, STOP / START = no reminders / reminders again. Plain wording works too
 * ("send my last bill", "how much is due", "baki", "hisab"). Anything else, "hi" too, gets a menu to tap.
 * The customer is found by the mobile number saved on the client; a number that matches no client gets a
 * short general reply on the shared number, and nothing on a business's own number.
 */
final class Bot
{
    /** Words that say what the customer wants, anywhere in the message ("send my last bill", "kitna baaki hai"). */
    private const WORDS = [
        'BILL' => 'bill', 'BILLS' => 'bill', 'INVOICE' => 'bill', 'INVOICES' => 'bill',
        'BALANCE' => 'balance', 'BAL' => 'balance', 'DUE' => 'balance', 'DUES' => 'balance', 'OUTSTANDING' => 'balance', 'PENDING' => 'balance',
        'OWE' => 'balance', 'PAY' => 'balance', 'PAYMENT' => 'balance', 'UPI' => 'balance', 'BAKI' => 'balance', 'BAAKI' => 'balance', 'BAKAYA' => 'balance',
        'LEDGER' => 'ledger', 'STATEMENT' => 'ledger', 'HISAB' => 'ledger', 'HISAAB' => 'ledger', 'KHATA' => 'ledger', 'KHATU' => 'ledger',
    ];

    /** Words that count only as the whole message, so "don't stop" does not stop reminders. */
    private const COMMANDS = ['STOP' => 'stop', 'UNSUBSCRIBE' => 'stop', 'START' => 'start', 'SWITCH' => 'switch', 'MENU' => 'menu', 'HELP' => 'menu'];

    private const MAX_BILLS = 5;

    public function __construct(
        private readonly CurrentCompany $current,
        private readonly GraphClient $graph,
        private readonly Sender $sender,
        private readonly Documents $documents,
        private readonly PayLinks $payLinks,
        private readonly PostingEngine $posting,
        private readonly LedgerBalances $balances,
    ) {}

    public function handle(Channel $channel, string $waId, string $messageId, string $text): void
    {
        $from = Phone::wa($waId);
        $local = Phone::local($waId);
        $matches = $local === null ? [] : $this->matches($channel, $local);
        if ($from === null || $matches === []) {
            if ($channel->isShared() && $from !== null && Sender::allowed($from)) {
                $this->graph->text($channel, $from, (string) config('whatsapp.unknown_reply'));
            }

            return;
        }

        $conversation = WhatsAppConversation::query()->firstOrNew(['phone_number_id' => $channel->phoneNumberId, 'wa_id' => $from]);
        $conversation->last_inbound_at = now();
        $word = self::word($text);
        $pick = $this->pick($conversation, $matches, $word, $text);
        $conversation->save();

        if ($pick === null) {
            // Customer of several businesses on this number: ask which one first.
            $first = $matches[0];
            $this->sender->received($first['company'], $from, null, $messageId, $text);
            $this->choices($channel, $first['company'], $from, $matches);

            return;
        }

        ['company' => $company, 'ledger' => $ledger] = $pick;
        $this->sender->received($company, $from, $ledger->id, $messageId, $text);
        $this->current->runAs($company, fn () => match (self::intent($text)) {
            'bill' => $this->bill($channel, $company, $ledger, $from),
            'balance' => $this->reply($company, $from, 'balance', $this->balance($company, $ledger), $channel, $ledger->id),
            'ledger' => $this->statement($channel, $company, $ledger, $from),
            'stop' => $this->optIn($channel, $company, $ledger, $from, false),
            'start' => $this->optIn($channel, $company, $ledger, $from, true),
            default => $this->menu($channel, $company, $ledger, $from, count($matches) > 1),
        });
    }

    /**
     * Customers with this mobile number in the businesses that answer on this number.
     *
     * @return list<array{company: Company, ledger: Ledger}>
     */
    public function matches(Channel $channel, string $localMobile): array
    {
        $settings = WhatsAppSetting::query()->withoutGlobalScope('company')->where('bot_enabled', true)
            ->when($channel->isShared(), fn ($q) => $q->where('channel', 'shared'), fn ($q) => $q->where('company_id', $channel->ownerCompanyId)->where('channel', 'own'));
        $companies = Company::query()->whereIn('id', $settings->pluck('company_id'))->where('is_active', true)->orderBy('name')->get()->keyBy('id');
        if ($companies->isEmpty()) {
            return [];
        }
        $ledgers = Ledger::query()->withoutGlobalScope('company')->whereIn('company_id', $companies->keys())
            ->where('party_type', PartyType::Customer->value)->where('mobile', $localMobile)->where('is_active', true)
            ->orderBy('name')->orderBy('id')->get();

        $out = [];
        foreach ($companies as $company) {
            foreach ($ledgers->where('company_id', $company->id) as $ledger) {
                $out[] = ['company' => $company, 'ledger' => $ledger];
            }
        }

        return $out;
    }

    /**
     * The business and customer this chat is about: the only match, or the one the person picked.
     *
     * @param  list<array{company: Company, ledger: Ledger}>  $matches
     * @return array{company: Company, ledger: Ledger}|null
     */
    private function pick(WhatsAppConversation $conversation, array $matches, string $word, string $text): ?array
    {
        if (count($matches) === 1) {
            $conversation->forceFill(['company_id' => $matches[0]['company']->id, 'ledger_id' => $matches[0]['ledger']->id, 'choices' => null]);

            return $matches[0];
        }
        $find = fn (?int $company, ?int $ledger): ?array => collect($matches)->first(fn (array $m): bool => $m['company']->id === $company && $m['ledger']->id === $ledger);

        $number = trim($text);
        if (ctype_digit($number) && is_array($conversation->choices) && isset($conversation->choices[(int) $number - 1])) {
            $choice = $conversation->choices[(int) $number - 1];
            $picked = $find($choice['company_id'], $choice['ledger_id']);
            if ($picked !== null) {
                $conversation->forceFill(['company_id' => $choice['company_id'], 'ledger_id' => $choice['ledger_id'], 'choices' => null]);

                return $picked;
            }
        }
        if ($word !== 'SWITCH' && ($picked = $find($conversation->company_id, $conversation->ledger_id)) !== null) {
            return $picked;
        }
        $conversation->forceFill(['company_id' => null, 'ledger_id' => null, 'choices' => array_map(fn (array $m): array => ['company_id' => $m['company']->id, 'ledger_id' => $m['ledger']->id], $matches)]);

        return null;
    }

    /**
     * Customer of several businesses on this number: a list to tap (numbered text in the log and for old phones).
     *
     * @param  list<array{company: Company, ledger: Ledger}>  $matches
     */
    private function choices(Channel $channel, Company $company, string $to, array $matches): void
    {
        $body = 'Hello! Your number is with more than one business here. Which one do you want?';
        $rows = [];
        $lines = [$body];
        foreach (array_slice($matches, 0, 10) as $i => $m) {
            $rows[] = ['id' => (string) ($i + 1), 'title' => $m['company']->name, 'description' => $m['ledger']->name];
            $lines[] = ($i + 1).'. '.$m['company']->name.' ('.$m['ledger']->name.')';
        }
        $this->sendMenu($channel, $company, $to, null, $body, 'Choose business', $rows, implode("\n", $lines));
    }

    /** What the customer can ask for, as a list to tap. Any message that asks for nothing in particular, "hi" too, gets it. */
    private function menu(Channel $channel, Company $company, Ledger $ledger, string $to, bool $several): void
    {
        $body = 'Hello '.$ledger->name.'! This is '.$company->name.' on WhatsApp. What would you like? Tap below, or just type what you need, like "send my bill".';
        $rows = [
            ['id' => 'BILL', 'title' => 'Latest bill', 'description' => 'Your latest bill as a PDF'],
            ['id' => 'BALANCE', 'title' => 'Amount due and pay', 'description' => 'What is due, with a link to pay by UPI'],
            ['id' => 'LEDGER', 'title' => 'Account statement', 'description' => 'Your statement of this year as a PDF'],
            $ledger->whatsapp_opt_in
                ? ['id' => 'STOP', 'title' => 'Stop reminders', 'description' => 'No payment reminders here']
                : ['id' => 'START', 'title' => 'Get reminders', 'description' => 'Payment reminders here before bills are due'],
        ];
        if ($several) {
            $rows[] = ['id' => 'SWITCH', 'title' => 'Another business', 'description' => 'Pick another business on this number'];
        }
        $text = $body."\n".implode("\n", array_map(fn (array $r): string => $r['id'].': '.$r['title'], $rows));
        $this->sendMenu($channel, $company, $to, $ledger->id, $body, 'Choose', $rows, $text);
    }

    /** @param list<array{id: string, title: string, description: string}> $rows */
    private function sendMenu(Channel $channel, Company $company, string $to, ?int $ledgerId, string $body, string $button, array $rows, string $logText): void
    {
        $this->sender->send($company, $to, 'reply', fn (string $to): string => $this->graph->menu($channel, $to, $body, $button, $rows), ['ledger_id' => $ledgerId, 'body' => $logText]);
    }

    public function balance(Company $company, Ledger $ledger): string
    {
        $balance = $this->balances->balance($ledger);
        if (! $balance->isPositive()) {
            return $balance->isZero()
                ? 'Nothing is due to '.$company->name.'. Thank you!'
                : 'Nothing is due. '.$company->name.' holds ₹ '.Money::format($balance->abs()).' as advance from you.';
        }
        $lines = ['Your balance with '.$company->name.' is ₹ '.Money::format($balance).' to pay.'];
        $bills = BillReference::query()->with('voucher')->where('ledger_id', $ledger->id)->where('ref_type', BillRefType::New->value)
            ->whereHas('voucher', fn ($q) => $q->where('voucher_type', VoucherType::Sales->value)->where('status', VoucherStatus::Posted->value))
            ->orderBy('bill_date')->orderBy('id')->get()
            ->map(fn (BillReference $b): array => ['bill' => $b, 'pending' => $this->posting->outstanding($b)])
            ->filter(fn (array $b): bool => $b['pending']->isPositive())->values();
        if ($bills->isNotEmpty()) {
            $lines[] = '';
            $lines[] = 'Unpaid bills:';
        }
        foreach ($bills->take(self::MAX_BILLS) as $b) {
            /** @var BillReference $bill */
            $bill = $b['bill'];
            $line = '• '.$bill->bill_no.' of '.$bill->bill_date?->format('d-m-Y').': ₹ '.Money::format($b['pending'])
                .($bill->due_date !== null ? ', due '.$bill->due_date->format('d-m-Y') : '');
            $lines[] = $bill->voucher !== null ? $line.' — pay: '.$this->payLinks->url($bill->voucher) : $line;
        }
        if ($bills->count() > self::MAX_BILLS) {
            $lines[] = 'and '.($bills->count() - self::MAX_BILLS).' more. Reply LEDGER for the full statement.';
        }

        return implode("\n", $lines);
    }

    private function bill(Channel $channel, Company $company, Ledger $ledger, string $to): void
    {
        $voucher = Voucher::query()->where('party_ledger_id', $ledger->id)->where('voucher_type', VoucherType::Sales->value)
            ->where('status', VoucherStatus::Posted->value)->orderByDesc('date')->orderByDesc('id')->first();
        if ($voucher === null) {
            $this->reply($company, $to, 'reply', 'There is no bill for you yet from '.$company->name.'.', $channel, $ledger->id);

            return;
        }
        $bill = BillReference::query()->where('voucher_id', $voucher->id)->where('ref_type', BillRefType::New->value)->first();
        $pending = $bill !== null ? $this->posting->outstanding($bill) : null;
        $caption = 'Bill '.$voucher->voucher_number.' of '.$voucher->date->format('d-m-Y').' for ₹ '.Money::format($voucher->grand_total).'.'
            .($pending !== null && $pending->isPositive() ? ' Due: ₹ '.Money::format($pending).'. Pay: '.$this->payLinks->url($voucher) : '');

        $this->sender->send($company, $to, 'bill', function (string $to) use ($channel, $company, $voucher, $caption): string {
            $pdf = $this->documents->bill($company, $voucher);

            return $this->graph->document($channel, $to, $this->graph->upload($channel, $pdf['bytes'], $pdf['name']), $pdf['name'], $caption);
        }, ['ledger_id' => $ledger->id, 'voucher_id' => $voucher->id, 'body' => $caption]);
    }

    private function statement(Channel $channel, Company $company, Ledger $ledger, string $to): void
    {
        $body = 'Account statement of '.$ledger->name;
        $this->sender->send($company, $to, 'ledger', function (string $to) use ($channel, $company, $ledger): string {
            $pdf = $this->documents->statement($company, $ledger);
            $caption = 'Your account statement with '.$company->name.' from '.date('d-m-Y', (int) strtotime($pdf['from'])).' to '.date('d-m-Y', (int) strtotime($pdf['to'])).'.';

            return $this->graph->document($channel, $to, $this->graph->upload($channel, $pdf['bytes'], $pdf['name']), $pdf['name'], $caption);
        }, ['ledger_id' => $ledger->id, 'body' => $body]);
    }

    private function optIn(Channel $channel, Company $company, Ledger $ledger, string $to, bool $on): void
    {
        $ledger->whatsapp_opt_in = $on;
        $ledger->save();
        $this->reply($company, $to, 'reply', $on
            ? 'Done. '.$company->name.' will send you payment reminders here. Reply STOP to stop them.'
            : 'Done. '.$company->name.' will not send you payment reminders here any more. Reply START to get them again.', $channel, $ledger->id);
    }

    private function reply(Company $company, string $to, string $kind, string $text, Channel $channel, ?int $ledgerId = null): void
    {
        $this->sender->send($company, $to, $kind, fn (string $to): string => $this->graph->text($channel, $to, $text), ['ledger_id' => $ledgerId, 'body' => $text]);
    }

    /**
     * What a message asks for: bill, balance, ledger, stop, start, switch, menu, or null (answered with the menu).
     * A one-word command must be the whole message; the other words count anywhere, the first one found wins.
     */
    public static function intent(string $text): ?string
    {
        $words = array_values(array_filter(array_map(
            fn (string $w): string => strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $w)),
            preg_split('/\s+/', trim($text)) ?: []
        )));
        if (count($words) === 1 && isset(self::COMMANDS[$words[0]])) {
            return self::COMMANDS[$words[0]];
        }
        if (preg_match('/\bhow much\b/i', $text) === 1) {
            return 'balance';
        }
        foreach ($words as $word) {
            if (isset(self::WORDS[$word])) {
                return self::WORDS[$word];
            }
        }

        return null;
    }

    /** First word in capitals, without punctuation: "balance?" → BALANCE. */
    public static function word(string $text): string
    {
        $first = strtok(trim($text), " \n\t") ?: '';

        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $first));
    }
}
