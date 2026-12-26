<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\Accounting\LedgerBalances;
use App\Models\AccountGroup;
use App\Models\Ledger;
use App\Models\LedgerEntry;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * Ledger book with running balance (module 17 #4). Also cash book / bank book
 * (mode cash|bank = all ledgers of that group, or one ledger_id).
 */
class LedgerStatement extends Report
{
    public function __construct(private readonly LedgerBalances $balances, private readonly string $mode = 'ledger') {}

    public function key(): string
    {
        return match ($this->mode) {
            'cash' => 'cash-book', 'bank' => 'bank-book', default => 'ledger',
        };
    }

    public function title(): string
    {
        return match ($this->mode) {
            'cash' => 'Cash Book', 'bank' => 'Bank Book', default => 'Ledger Book',
        };
    }

    public function columns(array $filters): array
    {
        if ($this->mode === 'bank') {
            return [
                ['key' => 'date', 'label' => 'Date', 'type' => 'date'],
                ...(empty($filters['ledger_id']) ? [['key' => 'account', 'label' => 'Bank account', 'type' => 'text']] : []),
                ['key' => 'particulars', 'label' => 'Particulars', 'type' => 'text'],
                ['key' => 'reference', 'label' => 'Ref / cheque no.', 'type' => 'text'],
                ['key' => 'voucher_type', 'label' => 'Vch Type', 'type' => 'text'],
                ['key' => 'voucher_number', 'label' => 'Vch No', 'type' => 'text'],
                ['key' => 'debit', 'label' => 'Deposit', 'type' => 'money'],
                ['key' => 'credit', 'label' => 'Withdrawal', 'type' => 'money'],
                ['key' => 'balance', 'label' => 'Balance', 'type' => 'text'],
            ];
        }

        return [
            ['key' => 'date', 'label' => 'Date', 'type' => 'date'],
            ['key' => 'particulars', 'label' => 'Particulars', 'type' => 'text'],
            ['key' => 'voucher_type', 'label' => 'Vch Type', 'type' => 'text'],
            ['key' => 'voucher_number', 'label' => 'Vch No', 'type' => 'text'],
            ['key' => 'debit', 'label' => 'Debit', 'type' => 'money'],
            ['key' => 'credit', 'label' => 'Credit', 'type' => 'money'],
            ['key' => 'balance', 'label' => 'Balance', 'type' => 'text'],
        ];
    }

    /** The PDF exporter needs to know a ledger book from the cash and bank books (T-281). */
    public function run(array $filters): array
    {
        [$rows, $meta] = parent::run($filters);
        $meta['key'] = $this->key();

        return [$rows, $meta];
    }

    /** @return array{0: list<array<string, mixed>>, 1: array<string, mixed>} */
    public function forLedger(Ledger $ledger, ?string $from, ?string $to): array
    {
        return $this->run(['ledger_id' => $ledger->id, 'from' => $from, 'to' => $to]);
    }

    public static function drcr(BigDecimal $signed): string
    {
        return Money::format($signed->abs()).' '.($signed->isNegative() ? 'Cr' : 'Dr');
    }

    protected function rows(array $f): array
    {
        if (! empty($f['ledger_id'])) {
            $ledgerIds = [(int) Ledger::query()->findOrFail($f['ledger_id'])->id];
        } else {
            $key = $this->mode === 'bank' ? 'bank_accounts' : 'cash_in_hand';
            $ledgerIds = Ledger::query()->whereIn('group_id', AccountGroup::query()->where('system_key', $key)->firstOrFail()->descendantIds())->pluck('id')->all();
        }

        $prev = CarbonImmutable::parse($f['from'])->subDay()->toDateString();
        $opening = Money::sum($this->balances->closing($prev, $ledgerIds));
        $balance = $opening;
        $rows = [[
            'date' => $f['from'], 'particulars' => 'Opening Balance', 'voucher_type' => null, 'voucher_number' => null,
            'debit' => $opening->isNegative() ? null : self::money($opening), 'credit' => $opening->isNegative() ? self::money($opening->abs()) : null,
            'balance' => self::drcr($opening), 'balance_signed' => self::money($opening),
        ]];

        $names = $this->mode === 'bank' ? Ledger::withTrashed()->whereIn('id', $ledgerIds)->pluck('name', 'id') : collect();
        $entries = LedgerEntry::query()->with('voucher')->whereIn('ledger_id', $ledgerIds)->whereBetween('date', [$f['from'], $f['to']])
            ->orderBy('date')->orderBy('voucher_id')->orderBy('id')->get();

        // "Particulars" = the other side's ledger(s) of each voucher (Tally style).
        $voucherIds = $entries->pluck('voucher_id')->unique()->all();
        $others = LedgerEntry::query()->with('ledger')->whereIn('voucher_id', $voucherIds)->whereNotIn('ledger_id', $ledgerIds)->get()->groupBy('voucher_id');

        $dr = Money::zero();
        $cr = Money::zero();
        foreach ($entries as $e) {
            $d = Money::of($e->debit);
            $c = Money::of($e->credit);
            $dr = $dr->plus($d);
            $cr = $cr->plus($c);
            $balance = $balance->plus($d)->minus($c);
            $contra = $others->get($e->voucher_id, collect())->filter(fn ($o) => Money::of($e->debit)->isPositive() ? Money::of($o->credit)->isPositive() : Money::of($o->debit)->isPositive());
            $rows[] = [
                'date' => $e->date->toDateString(),
                'particulars' => $contra->count() === 1 ? $contra->first()->ledger->name : ($contra->count() > 1 ? '(as per details) '.$contra->first()->ledger->name.' +'.($contra->count() - 1) : ($e->voucher->billing_name ?? '')),
                'voucher_type' => $e->voucher->voucher_type->label(),
                'voucher_kind' => $e->voucher->voucher_type->value,
                'payment_mode' => $e->voucher->payment_mode?->value,
                // The biggest other-side ledger, for printed layouts that name one account per line (T-281).
                'main_account' => $contra->sort(fn ($a, $b) => Money::of($b->debit)->plus(Money::of($b->credit))->compareTo(Money::of($a->debit)->plus(Money::of($a->credit))))->first()?->ledger->name ?? ($e->voucher->billing_name ?? ''),
                'voucher_number' => $e->voucher->voucher_number,
                'voucher_id' => $e->voucher_id,
                'narration' => $e->voucher->narration,
                'reference' => $e->voucher->cheque_no ?: $e->voucher->reference_no,
                'account' => $names[$e->ledger_id] ?? null,
                'debit' => $d->isZero() ? null : self::money($d),
                'credit' => $c->isZero() ? null : self::money($c),
                'balance' => self::drcr($balance),
                'balance_signed' => self::money($balance),
            ];
        }

        return [$rows, [
            'opening' => self::money($opening),
            'debit' => self::money($dr),
            'credit' => self::money($cr),
            'closing' => self::money($balance),
            'closing_label' => self::drcr($balance),
        ]];
    }
}
