<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Enums\VoucherType;
use App\Models\Voucher;

/** Day book / voucher registers (module 17 #1, #12–17). filters: voucher_type */
class DayBook extends Report
{
    public function __construct(private readonly ?string $type = null, private readonly ?string $reportKey = null, private readonly ?string $reportTitle = null) {}

    public function key(): string
    {
        return $this->reportKey ?? 'day-book';
    }

    public function title(): string
    {
        return $this->reportTitle ?? 'Day Book';
    }

    public function columns(array $filters): array
    {
        return [
            ['key' => 'date', 'label' => 'Date', 'type' => 'date'],
            ['key' => 'particulars', 'label' => 'Particulars', 'type' => 'text'],
            ['key' => 'voucher_type', 'label' => 'Vch Type', 'type' => 'text'],
            ['key' => 'voucher_number', 'label' => 'Vch No', 'type' => 'text'],
            ['key' => 'payment_mode', 'label' => 'Mode', 'type' => 'text'],
            ['key' => 'debit', 'label' => 'Debit Amount', 'type' => 'money'],
            ['key' => 'credit', 'label' => 'Credit Amount', 'type' => 'money'],
            ['key' => 'status', 'label' => 'Status', 'type' => 'text'],
        ];
    }

    protected function rows(array $f): array
    {
        $type = $this->type ?? ($f['voucher_type'] ?? null);
        $vouchers = Voucher::query()->with(['party', 'cashBankLedger', 'items.ledger', 'originalVoucher'])
            ->whereBetween('date', [$f['from'], $f['to']])
            // Challans, proformas and stock vouchers are not accounting entries.
            ->whereNotIn('voucher_type', VoucherType::memoValues())
            ->when($type, fn ($q) => $q->where('voucher_type', $type))
            ->when(! empty($f['ledger_id']), fn ($q) => $q->whereHas('entries', fn ($e) => $e->where('ledger_id', (int) $f['ledger_id'])))
            ->orderBy('date')->orderBy('id')->get();

        $rows = [];
        foreach ($vouchers as $v) {
            $cancelled = $v->isCancelled();
            $particulars = match ($v->voucher_type->value) {
                'receipt', 'payment' => $v->items->map(fn ($i) => $i->ledger?->name)->filter()->implode(', '),
                'journal' => $v->items->where('dr_cr', 'dr')->map(fn ($i) => $i->ledger?->name)->filter()->implode(', '),
                default => $v->billing_name ?? $v->party->name ?? 'Cash',
            };
            if ($v->originalVoucher) {
                $particulars .= ' (against '.$v->originalVoucher->voucher_number.')';
            }
            $isCreditSide = in_array($v->voucher_type->value, ['purchase', 'gst_expense', 'asset_purchase', 'credit_note', 'receipt'], true);
            $rows[] = [
                'id' => $v->id,
                'date' => $v->date->toDateString(),
                'particulars' => $particulars,
                'voucher_type' => $v->voucher_type->label(),
                'voucher_number' => $v->voucher_number,
                'payment_mode' => $v->payment_mode?->label(),
                'debit' => $cancelled ? '0.00' : ($isCreditSide ? null : $v->grand_total),
                'credit' => $cancelled ? '0.00' : ($isCreditSide ? $v->grand_total : null),
                'status' => $v->status->value,
            ];
        }

        return [$rows, self::totalsOf($rows, ['debit', 'credit'])];
    }
}
