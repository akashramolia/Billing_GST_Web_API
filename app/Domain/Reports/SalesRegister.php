<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Enums\VoucherType;
use App\Models\Voucher;

/**
 * Sales / purchase register: voucher-wise, or grouped by day, month, year, party (module 16).
 * filters: from, to, fy, group_by (none|day|month|year|party), party_id, include_cancelled
 */
class SalesRegister extends Report
{
    protected VoucherType $type = VoucherType::Sales;

    public function key(): string
    {
        return 'sales-register';
    }

    public function title(): string
    {
        return 'Sales Register';
    }

    public function columns(array $filters): array
    {
        $amounts = [
            ['key' => 'taxable', 'label' => 'Taxable', 'type' => 'money'],
            ['key' => 'cgst', 'label' => 'CGST', 'type' => 'money'],
            ['key' => 'sgst', 'label' => 'SGST', 'type' => 'money'],
            ['key' => 'igst', 'label' => 'IGST', 'type' => 'money'],
            ['key' => 'round_off', 'label' => 'Round Off', 'type' => 'money'],
            ['key' => 'total', 'label' => 'Total', 'type' => 'money'],
        ];
        $groupBy = $filters['group_by'] ?? 'none';
        if ($groupBy !== 'none') {
            return array_merge([
                ['key' => 'period', 'label' => $groupBy === 'party' ? 'Party' : 'Period', 'type' => 'text'],
                ['key' => 'count', 'label' => 'Vouchers', 'type' => 'int'],
            ], $amounts);
        }

        return array_merge([
            ['key' => 'date', 'label' => 'Date', 'type' => 'date'],
            ['key' => 'voucher_number', 'label' => 'Voucher No', 'type' => 'text'],
        ], $this->type === VoucherType::Purchase ? [
            ['key' => 'reference_no', 'label' => 'Supplier Bill No', 'type' => 'text'],
            ['key' => 'reference_date', 'label' => 'Bill Date', 'type' => 'date'],
        ] : [], [
            ['key' => 'party', 'label' => 'Party', 'type' => 'text'],
            ['key' => 'gstin', 'label' => 'GSTIN', 'type' => 'text'],
        ], $amounts, [['key' => 'status', 'label' => 'Status', 'type' => 'text']]);
    }

    protected function rows(array $f): array
    {
        $groupBy = $f['group_by'] ?? 'none';
        $q = Voucher::query()
            ->leftJoin('ledgers', 'ledgers.id', '=', 'vouchers.party_ledger_id')
            ->where('vouchers.voucher_type', $this->type->value)
            ->whereBetween('vouchers.date', [$f['from'], $f['to']])
            ->when(! empty($f['party_id']), fn ($q) => $q->where('vouchers.party_ledger_id', (int) $f['party_id']));

        if ($groupBy === 'none') {
            if (empty($f['include_cancelled'])) {
                $q->where('vouchers.status', 'posted');
            }
            $rows = $q->orderBy('vouchers.date')->orderBy('vouchers.number_seq')
                ->get(['vouchers.*', 'ledgers.name as party_name'])
                ->map(function (Voucher $v) {
                    $cancelled = $v->isCancelled();
                    $z = '0.00';

                    return [
                        'id' => $v->id,
                        'date' => $v->date->toDateString(),
                        'voucher_number' => $v->voucher_number,
                        'reference_no' => $v->reference_no,
                        'reference_date' => $v->reference_date?->toDateString(),
                        'party' => $v->billing_name ?? $v->getAttribute('party_name') ?? 'Cash',
                        'gstin' => $v->billing_gstin,
                        'taxable' => $cancelled ? $z : $v->taxable_total,
                        'cgst' => $cancelled ? $z : $v->cgst_total,
                        'sgst' => $cancelled ? $z : $v->sgst_total,
                        'igst' => $cancelled ? $z : $v->igst_total,
                        'round_off' => $cancelled ? $z : $v->round_off,
                        'total' => $cancelled ? $z : $v->grand_total,
                        'status' => $v->status->value,
                    ];
                })->all();
        } else {
            $expr = match ($groupBy) {
                'day' => "DATE_FORMAT(vouchers.date, '%Y-%m-%d')",
                'month' => "DATE_FORMAT(vouchers.date, '%Y-%m')",
                'year' => 'YEAR(vouchers.date)',
                'party' => "COALESCE(ledgers.name, 'Cash')",
                default => "DATE_FORMAT(vouchers.date, '%Y-%m')",
            };
            $rows = $q->where('vouchers.status', 'posted')
                ->groupByRaw($expr)->orderByRaw($expr)
                ->selectRaw("{$expr} as period, COUNT(*) as cnt, SUM(taxable_total) as taxable, SUM(cgst_total) as cgst, SUM(sgst_total) as sgst, SUM(igst_total) as igst, SUM(round_off) as round_off, SUM(grand_total) as total")
                ->toBase()->get()
                ->map(fn ($r) => [
                    'period' => (string) $r->period,
                    'count' => (int) $r->cnt,
                    'taxable' => self::money((string) $r->taxable), 'cgst' => self::money((string) $r->cgst), 'sgst' => self::money((string) $r->sgst),
                    'igst' => self::money((string) $r->igst), 'round_off' => self::money((string) $r->round_off), 'total' => self::money((string) $r->total),
                ])->all();
        }

        $totals = self::totalsOf($rows, ['taxable', 'cgst', 'sgst', 'igst', 'round_off', 'total']);
        $totals['count'] = $groupBy === 'none' ? count(array_filter($rows, fn ($r) => $r['status'] === 'posted')) : array_sum(array_column($rows, 'count'));

        return [$rows, $totals];
    }
}
