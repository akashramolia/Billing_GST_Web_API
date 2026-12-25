<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Models\EInvoice;
use App\Models\EwayBill;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;

/** E-way bill register and e-invoice register (module 28), by bill date. A cancelled one is listed but not in the total. filters: from, to, party_id */
class PortalRegister extends Report
{
    public function __construct(private readonly bool $eway) {}

    public function key(): string
    {
        return $this->eway ? 'eway-bill-register' : 'e-invoice-register';
    }

    public function title(): string
    {
        return $this->eway ? 'E-way Bill Register' : 'E-invoice Register';
    }

    public function columns(array $filters): array
    {
        $text = fn (string $key, string $label): array => ['key' => $key, 'label' => $label, 'type' => 'text'];

        return [
            ['key' => 'date', 'label' => 'Bill Date', 'type' => 'date'],
            $text('voucher_number', 'Bill No'),
            $text('party', 'Party'),
            ...($this->eway
                ? [$text('number', 'E-way Bill No'), $text('made_at', 'Made On'), $text('valid_until', 'Valid Until'), $text('transport', 'Transport')]
                : [$text('irn', 'IRN'), $text('ack_no', 'Ack No'), $text('made_at', 'Ack On')]),
            $text('status', 'Status'),
            ['key' => 'amount', 'label' => 'Bill Amount', 'type' => 'money'],
        ];
    }

    protected function rows(array $f): array
    {
        $inPeriod = fn (Builder $q) => $q->whereBetween('date', [$f['from'], $f['to']])->when(! empty($f['party_id']), fn (Builder $q) => $q->where('party_ledger_id', (int) $f['party_id']));
        $records = $this->eway
            ? EwayBill::query()->whereNotNull('number')->with('voucher.party')->whereHas('voucher', $inPeriod)->get()
            : EInvoice::query()->with('voucher.party')->whereHas('voucher', $inPeriod)->get();
        $total = Money::zero();
        $rows = [];
        foreach ($records->sortBy(fn (EwayBill|EInvoice $r): array => [$r->voucher->date->toDateString(), $r->id]) as $r) {
            $v = $r->voucher;
            if ($r->status === EwayBill::ACTIVE) {
                $total = $total->plus(Money::of($v->grand_total));
            }
            $rows[] = [
                'id' => $v->id, 'voucher_type' => $v->voucher_type->value, 'date' => $v->date->toDateString(), 'voucher_number' => $v->voucher_number, 'party' => $v->billing_name ?? $v->party->name ?? 'Cash',
                'status' => EwayBill::STATUS[$r->status], 'amount' => self::money($v->grand_total),
            ] + ($r instanceof EwayBill
                ? ['number' => $r->number, 'made_at' => $r->generated_at?->format('d-m-Y H:i'), 'valid_until' => $r->valid_until?->format('d-m-Y H:i'),
                    'transport' => implode(' · ', array_filter([EwayBill::MODES[$r->transport_mode], $r->vehicle_no ?? $r->transport_doc_no ?? $r->transporter_name]))]
                : ['irn' => $r->irn, 'ack_no' => $r->ack_no, 'made_at' => $r->ack_at->format('d-m-Y H:i')]);
        }

        return [$rows, ['amount' => self::money($total)]];
    }
}
