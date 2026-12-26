<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp;

use App\Domain\Accounting\PostingEngine;
use App\Domain\Exceptions\DomainException;
use App\Enums\BillRefType;
use App\Enums\PartyType;
use App\Enums\VoucherStatus;
use App\Enums\VoucherType;
use App\Models\BillReference;
use App\Models\Company;
use App\Models\Ledger;
use App\Models\User;
use App\Models\Voucher;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppSetting;
use App\Support\Money;
use App\Support\Tenancy\CurrentCompany;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Payment reminders for unpaid sales bills on WhatsApp (module 33): the "Send WhatsApp reminder" action and the
 * daily run of each company's rules (days before the due date, on it, days after). A reminder is the approved
 * utility template with the bill PDF on top and a "Pay now" button to the bill's pay page.
 */
final class Reminders
{
    public function __construct(
        private readonly CurrentCompany $current,
        private readonly Channels $channels,
        private readonly GraphClient $graph,
        private readonly Sender $sender,
        private readonly Documents $documents,
        private readonly PayLinks $payLinks,
        private readonly PostingEngine $posting,
    ) {}

    /** What is still due on a sales bill; null when the customer has no bill-wise tracking, so it can't be told. */
    public function pending(Voucher $voucher): ?BigDecimal
    {
        $bill = $this->bill($voucher);

        return $bill === null ? null : $this->posting->outstanding($bill);
    }

    public function dueDate(Voucher $voucher): ?CarbonImmutable
    {
        $date = $this->bill($voucher)->due_date ?? $voucher->due_date;

        return $date === null ? null : CarbonImmutable::parse($date);
    }

    /**
     * Why this bill can't get a reminder now, in words for the screen; null when it can.
     */
    public function refusal(Company $company, Voucher $voucher): ?string
    {
        return $this->current->runAs($company, function () use ($company, $voucher): ?string {
            $party = $voucher->party()->first(); // fresh: consent may have changed since the bill was loaded
            $pending = $this->pending($voucher);

            return match (true) {
                $voucher->voucher_type !== VoucherType::Sales => 'Reminders are only for sales bills.',
                $voucher->isCancelled() => 'This bill is cancelled.',
                $this->channels->forCompany($company) === null => WhatsAppException::notSetUp()->getMessage(),
                $party === null => 'This bill has no customer.',
                Phone::wa($party->mobile) === null => $party->name.' has no mobile number. Add it to the client first.',
                ! $party->whatsapp_opt_in => $party->name.' has not agreed to get WhatsApp messages. Tick "Agreed to WhatsApp messages" on the client once they agree.',
                $pending === null => 'Turn on bill-wise tracking for '.$party->name.' so the app knows what is still due on this bill.',
                ! $pending->isPositive() => 'Nothing is due on this bill.',
                default => null,
            };
        });
    }

    /** Sends a reminder now; throws with the reason when the bill can't get one. */
    public function send(Company $company, Voucher $voucher, ?User $user = null, ?string $key = null): WhatsAppMessage
    {
        $refusal = $this->refusal($company, $voucher);
        if ($refusal !== null) {
            throw new DomainException($refusal, 'WHATSAPP_REMINDER_REFUSED');
        }

        return $this->current->runAs($company, function () use ($company, $voucher, $user, $key): WhatsAppMessage {
            /** @var Channel $channel */
            $channel = $this->channels->forCompany($company);
            /** @var Ledger $party */
            $party = $voucher->party()->first();
            $to = (string) Phone::wa($party->mobile);
            $pending = (string) Money::format($this->pending($voucher));
            $due = $this->dueDate($voucher);
            $params = [
                $voucher->billing_name ?: $party->name,
                $company->name,
                (string) $voucher->voucher_number,
                $pending,
                $due?->format('d-m-Y') ?? $voucher->date->format('d-m-Y'),
            ];
            $template = (string) config('whatsapp.reminder_template');

            return $this->sender->send($company, $to, 'reminder', function (string $to) use ($channel, $company, $voucher, $params, $template): string {
                $pdf = $this->documents->bill($company, $voucher);
                $media = $this->graph->upload($channel, $pdf['bytes'], $pdf['name']);
                $components = [
                    ['type' => 'header', 'parameters' => [['type' => 'document', 'document' => ['id' => $media, 'filename' => $pdf['name']]]]],
                    ['type' => 'body', 'parameters' => array_map(fn (string $p): array => ['type' => 'text', 'text' => self::param($p)], $params)],
                ];
                if (config('whatsapp.reminder_pay_button')) {
                    $components[] = ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => $this->payLinks->token($voucher)]]];
                }

                return $this->graph->template($channel, $to, $template, (string) config('whatsapp.template_language'), $components);
            }, [
                'ledger_id' => $party->id, 'voucher_id' => $voucher->id, 'user_id' => $user?->id, 'template' => $template, 'reminder_key' => $key,
                'body' => 'Reminder for bill '.$voucher->voucher_number.': ₹ '.$pending.' due '.($due?->format('d-m-Y') ?? '—'),
            ]);
        });
    }

    /**
     * Bills of a company whose reminder falls on this day, with the reminder's key.
     *
     * @return list<array{voucher: Voucher, key: string}>
     */
    public function due(Company $company, CarbonImmutable $today): array
    {
        $setting = $this->channels->setting($company);
        if ($setting === null || ! $setting->reminders_auto || $this->channels->forCompany($company) === null) {
            return [];
        }

        return $this->current->runAs($company, function () use ($setting, $today): array {
            $keys = self::keys($setting, $today);
            if ($keys === []) {
                return [];
            }
            $bills = BillReference::query()->with(['voucher.party'])->where('ref_type', BillRefType::New->value)
                ->whereIn('due_date', array_keys($keys))
                ->whereHas('voucher', fn ($q) => $q->where('voucher_type', VoucherType::Sales->value)->where('status', VoucherStatus::Posted->value))
                ->whereHas('ledger', fn ($q) => $q->where('party_type', PartyType::Customer->value)->where('whatsapp_opt_in', true))
                ->orderBy('due_date')->orderBy('id')->get();

            $out = [];
            foreach ($bills as $bill) {
                $voucher = $bill->voucher;
                $key = $keys[$bill->due_date?->toDateString() ?? ''] ?? null;
                if ($voucher === null || $key === null || ! $this->posting->outstanding($bill)->isPositive()) {
                    continue;
                }
                if (WhatsAppMessage::query()->where('voucher_id', $voucher->id)->where('reminder_key', $key)->exists()) {
                    continue; // already sent (or tried) today
                }
                $out[] = ['voucher' => $voucher, 'key' => $key];
            }

            return $out;
        });
    }

    /**
     * Sends the day's reminders of every company that has automatic reminders on. Run once a day by the scheduler.
     *
     * @return array{sent: int, failed: int, skipped: int}
     */
    public function runDue(?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();
        $counts = ['sent' => 0, 'failed' => 0, 'skipped' => 0];
        $companyIds = WhatsAppSetting::query()->withoutGlobalScope('company')->where('reminders_auto', true)->pluck('company_id');
        foreach (Company::query()->whereIn('id', $companyIds)->where('is_active', true)->get() as $company) {
            foreach ($this->due($company, $today) as $item) {
                try {
                    $row = $this->send($company, $item['voucher'], null, $item['key']);
                    $counts[$row->status === 'sent' ? 'sent' : ($row->status === 'failed' ? 'failed' : 'skipped')]++;
                } catch (DomainException $e) {
                    $counts['skipped']++;
                } catch (\Throwable $e) {
                    $counts['failed']++;
                    Log::warning('WhatsApp reminder failed', ['company' => $company->id, 'voucher' => $item['voucher']->id, 'error' => $e->getMessage()]);
                }
            }
        }

        return $counts;
    }

    /**
     * Due date => reminder key of the reminders that fall on this day.
     *
     * @return array<string, string>
     */
    public static function keys(WhatsAppSetting $setting, CarbonImmutable $today): array
    {
        $keys = [];
        if ($setting->remind_before_days) {
            $keys[$today->addDays($setting->remind_before_days)->toDateString()] = 'before-'.$setting->remind_before_days;
        }
        if ($setting->remind_on_due) {
            $keys[$today->toDateString()] = 'due';
        }
        if ($setting->remind_after_days) {
            $keys[$today->subDays($setting->remind_after_days)->toDateString()] = 'after-'.$setting->remind_after_days;
        }

        return $keys;
    }

    /** Meta refuses template parameters with new lines, tabs or more than four spaces in a row. */
    public static function param(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return $text === '' ? '-' : mb_substr($text, 0, 200);
    }

    private function bill(Voucher $voucher): ?BillReference
    {
        return BillReference::query()->where('voucher_id', $voucher->id)->where('ref_type', BillRefType::New->value)->first();
    }
}
