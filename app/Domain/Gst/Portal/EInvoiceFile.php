<?php

declare(strict_types=1);

namespace App\Domain\Gst\Portal;

use App\Domain\Gst\Returns\PortalJson;
use App\Enums\VoucherType;
use App\Models\Voucher;
use App\Support\Money;
use Brick\Math\RoundingMode;

/** The JSON file (schema 1.1, form INV-01) for "Bulk upload" on the e-invoice portal: bills and credit notes to registered buyers (module 28). */
final class EInvoiceFile extends PortalDocument
{
    public const TYPES = [VoucherType::Sales, VoucherType::CreditNote];

    public function problems(Voucher $v): array
    {
        $out = $this->commonProblems($v, (string) $v->voucher_number);
        $party = $v->party->name ?? $v->billing_name ?? 'the customer';
        if ($this->gstin($v) === null) {
            $out[] = "{$party} has no GSTIN; an e-invoice is only for registered buyers";
        } elseif (! $this->validGstin($v)) {
            $out[] = 'GSTIN '.$this->gstin($v).' is not valid';
        }
        foreach (['company' => $this->company->city, $party => $v->party?->city] as $who => $city) {
            if (mb_strlen(trim((string) $city)) < 3) {
                $out[] = "city of {$who} is missing";
            }
        }
        if (mb_strlen(self::lines($v->billing_address ?: $v->party?->address, 100)[0]) < 3) {
            $out[] = "address of {$party} is missing";
        }

        return $out;
    }

    /** @param iterable<Voucher> $vouchers with self::RELATIONS loaded */
    public function build(iterable $vouchers): string
    {
        $list = [];
        foreach ($vouchers as $v) {
            $list[] = $this->invoice($v);
        }

        return PortalJson::encode($list);
    }

    /** @return array<string, mixed> */
    private function invoice(Voucher $v): array
    {
        $n = PortalJson::num(...);
        $items = $this->items($v);
        $lines = [];
        foreach ($items as $k => $i) {
            $service = self::isService($i);
            $taxable = Money::of($i->taxable_amount);
            $gross = $taxable->plus(Money::of($i->discount_amount));
            $qty = Money::of($i->qty)->isPositive() ? Money::of($i->qty) : Money::of('1'); // notes without stock have an amount only
            $tax = Money::sum([$i->cgst_amount, $i->sgst_amount, $i->igst_amount]);
            $lines[] = [
                'SlNo' => (string) ($k + 1),
                'PrdDesc' => self::cut($this->itemName($i), 300),
                'IsServc' => $service ? 'Y' : 'N',
                'HsnCd' => self::hsn($i),
                'Qty' => $n($qty, 3),
                'Unit' => $i->unit->uqc ?? 'OTH',
                'UnitPrice' => $n($gross->dividedBy($qty, 3, RoundingMode::HalfUp), 3),
                'TotAmt' => $n($gross),
                'Discount' => $n($i->discount_amount),
                'AssAmt' => $n($taxable),
                'GstRt' => $n($i->gst_rate, 3),
                'IgstAmt' => $n($i->igst_amount),
                'CgstAmt' => $n($i->cgst_amount),
                'SgstAmt' => $n($i->sgst_amount),
                'TotItemVal' => $n($taxable->plus($tax)),
            ];
        }
        [$s1, $s2] = self::lines($this->company->address, 100);
        [$b1, $b2] = self::lines($v->billing_address ?: $v->party?->address, 100);
        $buyerState = (string) $this->partyState($v);

        return array_filter([
            'Version' => '1.1',
            'TranDtls' => ['TaxSch' => 'GST', 'SupTyp' => 'B2B', 'RegRev' => $v->reverse_charge ? 'Y' : 'N', 'EcmGstin' => null, 'IgstOnIntra' => 'N'],
            'DocDtls' => ['Typ' => $v->voucher_type === VoucherType::CreditNote ? 'CRN' : 'INV', 'No' => $v->voucher_number, 'Dt' => $v->date->format('d/m/Y')],
            'SellerDtls' => self::party((string) $this->company->gstin, $this->company->name, $s1, $s2, $this->company->city, (string) $this->company->pincode, substr((string) $this->company->gstin, 0, 2)),
            'BuyerDtls' => self::party((string) $this->gstin($v), $v->billing_name ?? $v->party?->name, $b1, $b2, $v->party?->city, (string) $v->party?->pincode, $buyerState) + ['Pos' => $v->placeOfSupply->gst_code ?? $buyerState],
            'ItemList' => $lines,
            'ValDtls' => [
                'AssVal' => $n($v->taxable_total), 'CgstVal' => $n($v->cgst_total), 'SgstVal' => $n($v->sgst_total), 'IgstVal' => $n($v->igst_total),
                'OthChrg' => $n($this->otherCharges($v)), 'RndOffAmt' => $n($v->round_off), 'TotInvVal' => $n($v->grand_total),
            ],
            'RefDtls' => $v->originalVoucher === null ? null : ['PrecDocDtls' => [['InvNo' => $v->originalVoucher->voucher_number, 'InvDt' => $v->originalVoucher->date->format('d/m/Y')]]],
        ], fn ($part): bool => $part !== null);
    }

    /** @return array<string, mixed> */
    private static function party(string $gstin, ?string $name, string $addr1, string $addr2, ?string $city, string $pin, string $state): array
    {
        $out = ['Gstin' => $gstin, 'LglNm' => self::cut($name, 100), 'Addr1' => $addr1, 'Loc' => self::cut($city, 50), 'Pin' => (int) $pin, 'Stcd' => $state];

        return mb_strlen($addr2) >= 3 ? $out + ['Addr2' => $addr2] : $out;
    }
}
