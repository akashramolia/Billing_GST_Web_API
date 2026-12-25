<?php

declare(strict_types=1);

namespace App\Domain\Gst\Portal;

use App\Domain\Gst\GstinValidator;
use App\Models\Company;
use App\Models\Voucher;
use App\Models\VoucherItem;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Illuminate\Support\Str;

/** What the e-way bill and e-invoice files have in common: the two parties, the goods lines and the checks (module 28). */
abstract class PortalDocument
{
    /** Relations to load on the vouchers. */
    public const RELATIONS = ['items.product', 'items.unit', 'party.state', 'placeOfSupply', 'originalVoucher'];

    public function __construct(protected readonly Company $company) {}

    /** What has to be corrected before the portal takes this voucher. @return list<string> */
    abstract public function problems(Voucher $v): array;

    /** @return list<string> */
    protected function commonProblems(Voucher $v, string $number): array
    {
        $out = [];
        $company = 'the company (Company settings)';
        if (! $this->company->gstin) {
            $out[] = "GSTIN of {$company} is missing";
        }
        if (blank($this->company->address)) {
            $out[] = "address of {$company} is missing";
        }
        if (! self::isPincode($this->company->pincode)) {
            $out[] = "PIN code of {$company} is missing";
        }
        $party = $v->party->name ?? $v->billing_name ?? 'the party';
        if (! self::isPincode($v->party?->pincode)) {
            $out[] = "PIN code of {$party} is missing";
        }
        if ($this->partyState($v) === null) {
            $out[] = "state of {$party} is missing";
        }
        if (! preg_match('#^[A-Za-z1-9][A-Za-z0-9/-]{0,15}$#', $number)) {
            $out[] = "number {$number} is not accepted: at most 16 letters, digits, / or -";
        }
        foreach ($this->items($v) as $i) {
            if (! preg_match('/^\d{4}(\d{2}(\d{2})?)?$/', self::hsn($i))) {
                $out[] = 'HSN code of '.$this->itemName($i).' is missing';
            }
        }

        return array_values(array_unique($out));
    }

    /** Lines with a taxable value; charges after tax are added as "other". @return list<VoucherItem> */
    protected function items(Voucher $v): array
    {
        return array_values($v->items->reject(fn (VoucherItem $i): bool => $i->isOtherCharge($v))->all());
    }

    protected function otherCharges(Voucher $v): BigDecimal
    {
        return Money::sum($v->items->filter(fn (VoucherItem $i): bool => $i->isOtherCharge($v))->map(fn (VoucherItem $i): string => (string) $i->line_total)->all());
    }

    protected function itemName(VoucherItem $i): string
    {
        return $i->product->name ?? $i->description ?? 'Item '.$i->line_no;
    }

    public static function hsn(VoucherItem $i): string
    {
        return (string) ($i->hsn_sac ?: $i->product?->hsn_sac);
    }

    public static function isService(VoucherItem $i): bool
    {
        return $i->product?->type === 'service' || str_starts_with(self::hsn($i), '99');
    }

    protected function gstin(Voucher $v): ?string
    {
        $gstin = strtoupper(trim((string) ($v->billing_gstin ?: $v->party?->gstin)));

        return $gstin === '' ? null : $gstin;
    }

    protected function validGstin(Voucher $v): bool
    {
        $gstin = $this->gstin($v);

        return $gstin !== null && GstinValidator::hasValidChecksum($gstin);
    }

    /** Two-digit state code of the party: from the GSTIN, else its state, else the place of supply. */
    protected function partyState(Voucher $v): ?string
    {
        $gstin = $this->gstin($v);

        return $gstin !== null ? substr($gstin, 0, 2) : ($v->party?->state->gst_code ?? $v->placeOfSupply?->gst_code);
    }

    /** One address in two lines, cut at a word. @return array{0: string, 1: string} */
    protected static function lines(?string $address, int $max): array
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', str_replace(["\r\n", "\n"], ', ', (string) $address)), ' ,');
        if (mb_strlen($text) <= $max) {
            return [$text, ''];
        }
        $cut = mb_strrpos(mb_substr($text, 0, $max + 1), ' ') ?: $max;

        return [trim(mb_substr($text, 0, $cut), ' ,'), mb_substr(trim(mb_substr($text, $cut), ' ,'), 0, $max)];
    }

    protected static function cut(?string $text, int $max): string
    {
        return trim(mb_substr(Str::squish((string) $text), 0, $max));
    }

    private static function isPincode(?string $pin): bool
    {
        return preg_match('/^[1-9]\d{5}$/', (string) $pin) === 1;
    }
}
