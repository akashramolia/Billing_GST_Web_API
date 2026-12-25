<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Enums\VoucherType;
use App\Models\GstRate;
use App\Models\VoucherItem;
use App\Support\Money;
use App\Support\Tenancy\CurrentCompany;

/**
 * GST tax report by rate (client spec §7C). side=output (sales − credit notes) or input (purchases − debit notes).
 */
class GstRateWise extends Report
{
    public function key(): string
    {
        return 'gst-rate-wise';
    }

    public function title(): string
    {
        return 'GST Rate-wise Report';
    }

    public function columns(array $filters): array
    {
        return [
            ['key' => 'rate', 'label' => 'GST Rate', 'type' => 'text'],
            ['key' => 'taxable', 'label' => 'Taxable Amount', 'type' => 'money'],
            ['key' => 'cgst', 'label' => 'CGST', 'type' => 'money'],
            ['key' => 'sgst', 'label' => 'SGST', 'type' => 'money'],
            ['key' => 'igst', 'label' => 'IGST', 'type' => 'money'],
            ['key' => 'total_gst', 'label' => 'Total GST', 'type' => 'money'],
            ['key' => 'invoice_value', 'label' => 'Total Invoice Value', 'type' => 'money'],
        ];
    }

    protected function rows(array $f): array
    {
        $side = ($f['side'] ?? 'output') === 'input' ? 'input' : 'output';
        [$main, $note] = $side === 'output' ? [['sales'], 'credit_note'] : [VoucherType::inputTaxValues(), 'debit_note'];
        $net = ! array_key_exists('net_of_notes', $f) || filter_var($f['net_of_notes'], FILTER_VALIDATE_BOOL);

        $data = VoucherItem::query()->join('vouchers', 'vouchers.id', '=', 'voucher_items.voucher_id')
            ->where('vouchers.company_id', app(CurrentCompany::class)->id())
            ->where('vouchers.status', 'posted')
            ->whereIn('vouchers.voucher_type', $net ? [...$main, $note] : $main)
            ->where('vouchers.itc_eligible', true)
            ->whereBetween('vouchers.date', [$f['from'], $f['to']])
            ->groupBy('voucher_items.gst_rate', 'vouchers.voucher_type')
            ->selectRaw('voucher_items.gst_rate as rate, vouchers.voucher_type as vt, SUM(taxable_amount) as t, SUM(cgst_amount) as c, SUM(sgst_amount) as s, SUM(igst_amount) as i, SUM(line_total) as v')
            ->toBase()->get();

        $byRate = [];
        foreach (GstRate::query()->where('is_active', true)->orderBy('rate')->pluck('rate') as $r) {
            $byRate[Money::str($r)] = ['taxable' => Money::zero(), 'cgst' => Money::zero(), 'sgst' => Money::zero(), 'igst' => Money::zero(), 'value' => Money::zero()];
        }
        foreach ($data as $r) {
            $k = Money::str((string) $r->rate);
            $sign = $r->vt === $note ? -1 : 1;
            $byRate[$k] ??= ['taxable' => Money::zero(), 'cgst' => Money::zero(), 'sgst' => Money::zero(), 'igst' => Money::zero(), 'value' => Money::zero()];
            foreach (['taxable' => 't', 'cgst' => 'c', 'sgst' => 's', 'igst' => 'i', 'value' => 'v'] as $key => $col) {
                $amount = Money::of((string) $r->{$col});
                $byRate[$k][$key] = $byRate[$k][$key]->plus($sign < 0 ? $amount->negated() : $amount);
            }
        }

        ksort($byRate, SORT_NUMERIC);
        $rows = [];
        foreach ($byRate as $rate => $a) {
            $rows[] = [
                'rate' => rtrim(rtrim($rate, '0'), '.').'%',
                'gst_rate' => $rate,
                'taxable' => self::money($a['taxable']), 'cgst' => self::money($a['cgst']), 'sgst' => self::money($a['sgst']), 'igst' => self::money($a['igst']),
                'total_gst' => self::money($a['cgst']->plus($a['sgst'])->plus($a['igst'])),
                'invoice_value' => self::money($a['value']),
            ];
        }

        return [$rows, self::totalsOf($rows, ['taxable', 'cgst', 'sgst', 'igst', 'total_gst', 'invoice_value'])];
    }
}
