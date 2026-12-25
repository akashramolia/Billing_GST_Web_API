<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Enums\VoucherStatus;
use App\Enums\VoucherType;
use App\Models\Voucher;
use App\Support\Money;

/**
 * GST bill by bill (GST utility menu). output = sales less credit notes; input (ITC) = purchases,
 * GST expenses and fixed assets less debit notes; expenses whose GST can not be claimed are left out.
 * Notes are shown as minus amounts, so the totals tie to the tax ledgers. filters: from, to, party_id
 */
class GstRegister extends Report
{
    public function __construct(private readonly bool $input = false) {}

    public function key(): string
    {
        return $this->input ? 'gst-itc-register' : 'gst-output-register';
    }

    public function title(): string
    {
        return $this->input ? 'GST ITC Register' : 'GST Output Register';
    }

    public function columns(array $filters): array
    {
        return [
            ['key' => 'date', 'label' => 'Date', 'type' => 'date'],
            ['key' => 'voucher_type', 'label' => 'Type', 'type' => 'text'],
            ['key' => 'voucher_number', 'label' => 'Voucher No', 'type' => 'text'],
            ...($this->input ? [['key' => 'reference_no', 'label' => 'Supplier Bill No', 'type' => 'text']] : []),
            ['key' => 'party', 'label' => $this->input ? 'Supplier' : 'Customer', 'type' => 'text'],
            ['key' => 'gstin', 'label' => 'GSTIN', 'type' => 'text'],
            ['key' => 'taxable', 'label' => 'Taxable', 'type' => 'money'],
            ['key' => 'cgst', 'label' => 'CGST', 'type' => 'money'],
            ['key' => 'sgst', 'label' => 'SGST', 'type' => 'money'],
            ['key' => 'igst', 'label' => 'IGST', 'type' => 'money'],
            ['key' => 'total_gst', 'label' => 'Total GST', 'type' => 'money'],
        ];
    }

    protected function rows(array $f): array
    {
        [$main, $note] = $this->input ? [VoucherType::inputTaxValues(), 'debit_note'] : [['sales'], 'credit_note'];
        $rows = Voucher::query()->with('party')
            ->where('status', VoucherStatus::Posted->value)
            ->whereIn('voucher_type', [...$main, $note])
            ->where('itc_eligible', true)
            ->whereBetween('date', [$f['from'], $f['to']])
            ->when(! empty($f['party_id']), fn ($q) => $q->where('party_ledger_id', (int) $f['party_id']))
            ->orderBy('date')->orderBy('id')->get()
            ->map(function (Voucher $v) use ($note): array {
                $signed = fn (string $amount): string => self::money($v->voucher_type->value === $note ? Money::of($amount)->negated() : $amount);

                return [
                    'id' => $v->id,
                    'date' => $v->date->toDateString(),
                    'voucher_type' => $v->voucher_type->label(),
                    'voucher_number' => $v->voucher_number,
                    'reference_no' => $v->reference_no,
                    'party' => $v->billing_name ?? $v->party->name ?? 'Cash',
                    'gstin' => $v->billing_gstin,
                    'taxable' => $signed($v->taxable_total), 'cgst' => $signed($v->cgst_total),
                    'sgst' => $signed($v->sgst_total), 'igst' => $signed($v->igst_total),
                    'total_gst' => $signed((string) Money::sum([$v->cgst_total, $v->sgst_total, $v->igst_total])),
                ];
            })->values()->all();

        return [$rows, self::totalsOf($rows, ['taxable', 'cgst', 'sgst', 'igst', 'total_gst'])];
    }
}
