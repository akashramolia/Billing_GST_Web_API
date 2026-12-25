<?php

declare(strict_types=1);

namespace App\Domain\Gst\Portal;

use App\Domain\Gst\Returns\PortalJson;
use App\Enums\VoucherType;
use App\Models\EwayBill;
use App\Models\Voucher;
use App\Models\VoucherItem;
use App\Support\Money;

/**
 * The JSON file for "Generate bulk" on ewaybillgst.gov.in (module 28). Bills go out as a supply, delivery challans with their
 * own reason, purchase returns as "Other"; purchases and sales returns come in.
 */
final class EwayBillFile extends PortalDocument
{
    /** Vouchers that can move goods. */
    public const TYPES = [VoucherType::Sales, VoucherType::DeliveryChallan, VoucherType::Purchase, VoucherType::CreditNote, VoucherType::DebitNote];

    private const VERSION = '1.0.0621';

    public static function isInward(Voucher $v): bool
    {
        return $v->voucher_type === VoucherType::Purchase || $v->voucher_type === VoucherType::CreditNote;
    }

    /** @return array{0: int, 1: ?string} the portal's sub-supply code and its text for "Other" */
    public static function subType(Voucher $v): array
    {
        return match ($v->voucher_type) {
            VoucherType::CreditNote => [7, null],
            VoucherType::DebitNote => [8, 'Purchase return'],
            VoucherType::DeliveryChallan => [8, 'Delivery challan'],
            default => [1, null],
        };
    }

    public static function docNumber(Voucher $v): string
    {
        return (string) ($v->voucher_type === VoucherType::Purchase && $v->reference_no ? $v->reference_no : $v->voucher_number);
    }

    public function problems(Voucher $v): array
    {
        $out = $this->commonProblems($v, self::docNumber($v));
        if ($this->gstin($v) !== null && ! $this->validGstin($v)) {
            $out[] = 'GSTIN '.$this->gstin($v).' is not valid';
        }

        return $out;
    }

    /** @param iterable<EwayBill> $bills with voucher and self::RELATIONS loaded */
    public function build(iterable $bills): string
    {
        $list = [];
        foreach ($bills as $bill) {
            $list[] = $this->bill($bill);
        }

        return PortalJson::encode(['version' => self::VERSION, 'billLists' => $list]);
    }

    /** @return array<string, mixed> */
    private function bill(EwayBill $e): array
    {
        $v = $e->voucher;
        $n = PortalJson::num(...);
        $inward = self::isInward($v);
        $docDate = $v->voucher_type === VoucherType::Purchase ? $v->reference_date ?? $v->date : $v->date;
        [$a1, $a2] = self::lines($this->company->address, 120);
        $us = ['Gstin' => $this->company->gstin, 'TrdName' => self::cut($this->company->name, 100), 'Addr1' => $a1, 'Addr2' => $a2,
            'Place' => self::cut($this->company->city, 50), 'Pincode' => (int) $this->company->pincode, 'StateCode' => (int) substr((string) $this->company->gstin, 0, 2)];
        [$b1, $b2] = self::lines($v->billing_address ?: $v->party?->address, 120);
        $them = ['Gstin' => $this->gstin($v) ?? 'URP', 'TrdName' => self::cut($v->billing_name ?? $v->party?->name, 100), 'Addr1' => $b1, 'Addr2' => $b2,
            'Place' => self::cut($v->party?->city, 50), 'Pincode' => (int) $v->party?->pincode, 'StateCode' => (int) $this->partyState($v)];
        [$from, $to] = $inward ? [$them, $us] : [$us, $them];
        $items = $this->items($v);
        $tax = Money::sum([$v->cgst_total, $v->sgst_total, $v->igst_total]);

        $row = [
            'userGstin' => $this->company->gstin,
            'supplyType' => $inward ? 'I' : 'O',
            'subSupplyType' => $e->sub_type,
            'subSupplyDesc' => (string) $e->sub_type_text,
            'docType' => match (true) {
                ! in_array($v->voucher_type, [VoucherType::Sales, VoucherType::Purchase], true) => 'CHL',
                $tax->isZero() => 'BIL',
                default => 'INV',
            },
            'docNo' => self::docNumber($v),
            'docDate' => $docDate->format('d/m/Y'),
            'transType' => 1,
        ];
        foreach (['from' => $from, 'to' => $to] as $side => $party) {
            foreach ($party as $key => $value) {
                $row[$side.$key] = $value;
            }
            $row['actual'.ucfirst($side).'StateCode'] = $party['StateCode'];
        }

        return $row + [
            'totalValue' => $n($v->taxable_total),
            'cgstValue' => $n($v->cgst_total),
            'sgstValue' => $n($v->sgst_total),
            'igstValue' => $n($v->igst_total),
            'cessValue' => 0,
            'TotNonAdvolVal' => 0,
            'OthValue' => $n($this->otherCharges($v)->plus(Money::of($v->round_off))),
            'totInvValue' => $n($v->grand_total),
            'transMode' => $e->transport_mode,
            'transDistance' => $e->distance_km,
            'transporterName' => (string) $e->transporter_name,
            'transporterId' => (string) $e->transporter_id,
            'transDocNo' => (string) $e->transport_doc_no,
            'transDocDate' => (string) $e->transport_doc_date?->format('d/m/Y'),
            'vehicleNo' => (string) $e->vehicle_no,
            'vehicleType' => $e->vehicle_type,
            'mainHsnCode' => (int) self::hsn(collect($items)->first(fn (VoucherItem $i): bool => ! self::isService($i)) ?? $items[0]),
            'itemList' => array_map(function (VoucherItem $i, int $k) use ($v, $n): array {
                $half = Money::of($i->gst_rate)->dividedBy(2, 3);

                return [
                    'itemNo' => $k + 1,
                    'productName' => self::cut($this->itemName($i), 100),
                    'productDesc' => self::cut($i->description ?: $this->itemName($i), 100),
                    'hsnCode' => (int) self::hsn($i),
                    'quantity' => $n($i->qty, 3),
                    'qtyUnit' => $i->unit->uqc ?? 'OTH',
                    'taxableAmount' => $n($i->taxable_amount),
                    'sgstRate' => $v->is_interstate ? 0 : $n($half, 3),
                    'cgstRate' => $v->is_interstate ? 0 : $n($half, 3),
                    'igstRate' => $v->is_interstate ? $n($i->gst_rate, 3) : 0,
                    'cessRate' => 0,
                    'cessNonAdvol' => 0,
                ];
            }, $items, array_keys($items)),
        ];
    }
}
