<?php

declare(strict_types=1);

namespace App\Domain\Export;

use App\Enums\GroupNature;
use App\Models\AccountGroup;
use App\Models\Ledger;
use App\Models\Product;
use App\Models\Unit;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use XMLWriter;

/**
 * Masters that Tally needs before it can import our vouchers (module 20, "Export sales to Tally"): units, custom
 * groups, ledgers and stock items. Written without opening balances, so an import never changes Tally's openings.
 *
 * - Our default groups map to Tally's built-in (reserved) groups by system_key, whatever the user renamed them to.
 * - State names use Tally's spelling where it differs from ours.
 * - Characters XML 1.0 cannot hold are dropped. Tally's own "&#4;" prefix (as in "&#4; Any") is written as
 *   TALLY_CHR4 and swapped in by TallySalesXml at the end, because XMLWriter cannot write it.
 */
final class TallyMasters
{
    public const TALLY_CHR4 = '__TALLY_CHR4__';

    /** Our default group system_key => Tally's built-in group name. */
    public const RESERVED_GROUPS = [
        'capital' => 'Capital Account',
        'loans' => 'Loans (Liability)',
        'current_liabilities' => 'Current Liabilities',
        'fixed_assets' => 'Fixed Assets',
        'current_assets' => 'Current Assets',
        'investments' => 'Investments',
        'sales' => 'Sales Accounts',
        'purchase' => 'Purchase Accounts',
        'direct_income' => 'Direct Incomes',
        'indirect_income' => 'Indirect Incomes',
        'direct_expenses' => 'Direct Expenses',
        'indirect_expenses' => 'Indirect Expenses',
        'duties_taxes' => 'Duties & Taxes',
        'sundry_debtors' => 'Sundry Debtors',
        'sundry_creditors' => 'Sundry Creditors',
        'bank_accounts' => 'Bank Accounts',
        'cash_in_hand' => 'Cash-in-Hand',
        'stock_in_hand' => 'Stock-in-Hand',
        'branch_divisions' => 'Branch / Divisions',
        'reserves' => 'Reserves & Surplus',
        'suspense' => 'Suspense A/c',
    ];

    /** Our state name => Tally's spelling, where they differ. */
    public const TALLY_STATE_NAMES = [
        'Jammu and Kashmir' => 'Jammu & Kashmir',
        'Dadra and Nagar Haveli and Daman and Diu' => 'Dadra & Nagar Haveli and Daman & Diu',
        'Andaman and Nicobar Islands' => 'Andaman & Nicobar Islands',
    ];

    /** System tax ledger => Tally GST duty head. */
    private const DUTY_HEADS = [
        'output_cgst' => 'Central Tax', 'input_cgst' => 'Central Tax',
        'output_sgst' => 'State Tax', 'input_sgst' => 'State Tax',
        'output_igst' => 'Integrated Tax', 'input_igst' => 'Integrated Tax',
    ];

    /** @var array<int, AccountGroup> */
    private array $groups = [];

    /** Loads the current company's groups. Call inside CurrentCompany::runAs. */
    public function load(): void
    {
        $this->groups = AccountGroup::query()->orderBy('id')->get()->keyBy('id')->all();
    }

    /** Tally group name for one of our groups. */
    public function groupName(?AccountGroup $group): string
    {
        if ($group === null) {
            return 'Suspense A/c';
        }

        return $group->system_key !== null && isset(self::RESERVED_GROUPS[$group->system_key])
            ? self::RESERVED_GROUPS[$group->system_key]
            : self::clean($group->name);
    }

    public function isParty(Ledger $ledger): bool
    {
        $group = $this->groups[$ledger->group_id] ?? null;

        return $ledger->party_type !== null
            || ($group !== null && array_intersect($this->rootKeys($group), ['sundry_debtors', 'sundry_creditors']) !== []);
    }

    /**
     * Custom groups (not Tally's built-in ones) that the given ledgers sit under, parents first.
     *
     * @param  iterable<Ledger>  $ledgers
     */
    public function writeGroupsFor(XMLWriter $w, iterable $ledgers): void
    {
        $groups = [];
        foreach ($ledgers as $ledger) {
            $groups[] = $this->groups[$ledger->group_id] ?? null;
        }
        $this->writeGroups($w, $groups);
    }

    /** @param list<AccountGroup|null> $groups */
    private function writeGroups(XMLWriter $w, array $groups): void
    {
        $ordered = [];
        $done = [];
        $visit = function (?AccountGroup $g) use (&$visit, &$ordered, &$done): void {
            if ($g === null || isset($done[$g->id]) || isset(self::RESERVED_GROUPS[(string) $g->system_key])) {
                return;
            }
            $done[$g->id] = true;
            $visit($g->parent_id !== null ? ($this->groups[$g->parent_id] ?? null) : null);
            $ordered[] = $g;
        };
        foreach ($groups as $group) {
            $visit($group);
        }
        foreach ($ordered as $group) {
            self::message($w, fn () => $this->writeGroup($w, $group));
        }
    }

    /** Every custom group, with or without ledgers. */
    public function writeAllGroups(XMLWriter $w): void
    {
        $this->writeGroups($w, array_values($this->groups));
    }

    /** A product category. Tally calls it a stock group. */
    public function writeStockGroup(XMLWriter $w, string $category): void
    {
        self::message($w, function () use ($w, $category): void {
            $name = self::clean($category);
            $w->startElement('STOCKGROUP');
            $w->writeAttribute('NAME', $name);
            $w->writeAttribute('ACTION', 'Create');
            self::nameList($w, $name);
            $w->writeElement('PARENT', '');
            $w->writeElement('ISADDABLE', 'Yes');
            $w->endElement();
        });
    }

    /**
     * Ledger master. $opening (debit negative, as Tally signs it) only when a file is to carry the opening balances;
     * such a file also carries the credit days and bank details.
     */
    public function writeLedger(XMLWriter $w, Ledger $ledger, string $applicableFrom, ?BigDecimal $opening = null): void
    {
        self::message($w, function () use ($w, $ledger, $applicableFrom, $opening): void {
            $name = self::clean($ledger->name);
            $isParty = $this->isParty($ledger);
            $state = self::stateName($ledger->state?->name);
            $gstin = self::clean((string) $ledger->gstin);
            $address = self::addressLines($ledger->address, $ledger->city);

            $w->startElement('LEDGER');
            $w->writeAttribute('NAME', $name);
            $w->writeAttribute('ACTION', 'Create');
            if ($isParty && $address !== []) {
                self::list($w, 'ADDRESS', $address);
            }
            if ($isParty) {
                self::list($w, 'MAILINGNAME', [$name]);
            }
            $w->writeElement('PARENT', $this->groupName($this->groups[$ledger->group_id] ?? null));
            if ($isParty) {
                self::optional($w, 'EMAIL', $ledger->email);
                self::optional($w, 'LEDGERMOBILE', $ledger->mobile);
                self::optional($w, 'PINCODE', $ledger->pincode);
                self::optional($w, 'INCOMETAXNUMBER', $ledger->pan);
                $w->writeElement('COUNTRYNAME', 'India');
                $w->writeElement('COUNTRYOFRESIDENCE', 'India');
                $w->writeElement('GSTREGISTRATIONTYPE', self::registrationType($gstin));
                self::optional($w, 'LEDSTATENAME', $state);
                self::optional($w, 'PARTYGSTIN', $gstin);
            }
            if ($ledger->system_key !== null && isset(self::DUTY_HEADS[$ledger->system_key])) {
                $w->writeElement('TAXTYPE', 'GST');
                $w->writeElement('GSTDUTYHEAD', self::DUTY_HEADS[$ledger->system_key]);
            }
            if ($opening !== null) {
                $w->writeElement('OPENINGBALANCE', Money::str($opening));
                self::optional($w, 'BILLCREDITPERIOD', (int) $ledger->credit_days > 0 ? (int) $ledger->credit_days.' Days' : '');
                self::optional($w, 'BANKDETAILS', $ledger->bank_account_no);
                self::optional($w, 'IFSCODE', $ledger->ifsc);
            }
            $w->writeElement('ISBILLWISEON', self::yes($isParty && (bool) $ledger->maintain_bill_by_bill));
            $w->writeElement('AFFECTSSTOCK', 'No');
            $w->startElement('LANGUAGENAME.LIST');
            self::nameList($w, $name);
            $w->writeElement('LANGUAGEID', ' 1033');
            $w->endElement();
            if ($isParty) {
                $w->startElement('LEDGSTREGDETAILS.LIST');
                $w->writeElement('APPLICABLEFROM', $applicableFrom);
                $w->writeElement('GSTREGISTRATIONTYPE', self::registrationType($gstin));
                self::optional($w, 'PLACEOFSUPPLY', $state);
                self::optional($w, 'GSTIN', $gstin);
                $w->endElement();
                $w->startElement('LEDMAILINGDETAILS.LIST');
                if ($address !== []) {
                    self::list($w, 'ADDRESS', $address);
                }
                $w->writeElement('APPLICABLEFROM', $applicableFrom);
                self::optional($w, 'PINCODE', $ledger->pincode);
                $w->writeElement('MAILINGNAME', $name);
                self::optional($w, 'STATE', $state);
                $w->writeElement('COUNTRY', 'India');
                $w->endElement();
            }
            $w->endElement();
        });
    }

    public function writeUnit(XMLWriter $w, string $name, ?Unit $unit): void
    {
        self::message($w, function () use ($w, $name, $unit): void {
            $w->startElement('UNIT');
            $w->writeAttribute('NAME', $name);
            $w->writeAttribute('ACTION', 'Create');
            $w->writeElement('NAME', $name);
            self::optional($w, 'ORIGINALNAME', $unit?->name);
            $w->writeElement('ISSIMPLEUNIT', 'Yes');
            $w->writeElement('DECIMALPLACES', ' '.max(0, min(4, (int) ($unit->decimals ?? 0))));
            $w->endElement();
        });
    }

    /**
     * Stock item with its unit, HSN/SAC and GST rate (same rate in every state).
     *
     * @param  array{0: BigDecimal, 1: BigDecimal}|null  $opening  quantity and rate, only in a file that carries opening stock
     */
    public function writeStockItem(XMLWriter $w, string $name, ?Product $product, string $unit, string $hsn, string $gstRate, string $applicableFrom, ?string $category = null, ?array $opening = null): void
    {
        self::message($w, function () use ($w, $name, $product, $unit, $hsn, $gstRate, $applicableFrom, $category, $opening): void {
            $w->startElement('STOCKITEM');
            $w->writeAttribute('NAME', $name);
            $w->writeAttribute('ACTION', 'Create');
            $w->writeElement('PARENT', self::clean((string) $category));
            self::optional($w, 'DESCRIPTION', $product?->description);
            $w->writeElement('GSTAPPLICABLE', self::TALLY_CHR4.' Applicable');
            $w->writeElement('GSTTYPEOFSUPPLY', self::typeOfSupply($product));
            $w->writeElement('BASEUNITS', $unit);
            if ($opening !== null && $opening[0]->isPositive()) {
                [$qty, $rate] = $opening;
                $w->writeElement('OPENINGBALANCE', ' '.$qty->strippedOfTrailingZeros().' '.$unit);
                $w->writeElement('OPENINGVALUE', Money::str($qty->multipliedBy($rate)->negated()));
                $w->writeElement('OPENINGRATE', $rate->strippedOfTrailingZeros()->toScale(2, RoundingMode::HalfUp).'/'.$unit);
            }
            $w->startElement('GSTDETAILS.LIST');
            $w->writeElement('APPLICABLEFROM', $applicableFrom);
            $w->writeElement('CALCULATIONTYPE', 'On Value');
            self::optional($w, 'HSNCODE', $hsn);
            $w->writeElement('TAXABILITY', self::taxability($gstRate));
            $w->startElement('STATEWISEDETAILS.LIST');
            $w->writeElement('STATENAME', self::TALLY_CHR4.' Any');
            self::writeRateDetails($w, $gstRate);
            $w->endElement();
            $w->endElement();
            $w->startElement('LANGUAGENAME.LIST');
            self::nameList($w, $name);
            $w->writeElement('LANGUAGEID', ' 1033');
            $w->endElement();
            $w->endElement();
        });
    }

    /** RATEDETAILS.LIST for CGST, SGST/UTGST and IGST, as in Tally's own export. */
    public static function writeRateDetails(XMLWriter $w, string $gstRate): void
    {
        $rate = Money::of($gstRate);
        $half = $rate->dividedBy(2, 4);
        foreach (['CGST' => $half, 'SGST/UTGST' => $half, 'IGST' => $rate] as $head => $value) {
            $w->startElement('RATEDETAILS.LIST');
            $w->writeElement('GSTRATEDUTYHEAD', $head);
            $w->writeElement('GSTRATEVALUATIONTYPE', 'Based on Value');
            $w->writeElement('GSTRATE', ' '.$value->strippedOfTrailingZeros()->__toString());
            $w->endElement();
        }
    }

    public static function taxability(string $gstRate): string
    {
        return Money::of($gstRate)->isZero() ? 'Exempt' : 'Taxable';
    }

    public static function typeOfSupply(?Product $product): string
    {
        return $product !== null && ! $product->isGoods() ? 'Services' : 'Goods';
    }

    public static function unitName(?Unit $unit): string
    {
        $name = $unit !== null ? self::clean((string) $unit->code) : '';

        return $name !== '' ? $name : 'Nos';
    }

    public static function stateName(?string $name): ?string
    {
        return $name === null ? null : (self::TALLY_STATE_NAMES[$name] ?? $name);
    }

    public static function registrationType(string $gstin): string
    {
        return $gstin !== '' ? 'Regular' : 'Unregistered/Consumer';
    }

    /** @return list<string> */
    public static function addressLines(?string $address, ?string $city = null): array
    {
        $lines = array_values(array_filter(
            array_map(fn (string $l) => self::clean($l), preg_split('/\R/', (string) $address) ?: []),
            fn (string $l) => $l !== '',
        ));
        $city = self::clean((string) $city);
        if ($city !== '' && stripos(implode(' ', $lines), $city) === false) {
            $lines[] = $city;
        }

        return $lines;
    }

    public static function message(XMLWriter $w, callable $body): void
    {
        $w->startElement('TALLYMESSAGE');
        $w->writeAttribute('xmlns:UDF', 'TallyUDF');
        $body();
        $w->endElement();
    }

    public static function nameList(XMLWriter $w, string $name): void
    {
        $w->startElement('NAME.LIST');
        $w->writeAttribute('TYPE', 'String');
        $w->writeElement('NAME', $name);
        $w->endElement();
    }

    /** @param list<string> $values */
    public static function list(XMLWriter $w, string $tag, array $values): void
    {
        $w->startElement($tag.'.LIST');
        $w->writeAttribute('TYPE', 'String');
        foreach ($values as $value) {
            $w->writeElement($tag, $value);
        }
        $w->endElement();
    }

    public static function optional(XMLWriter $w, string $tag, mixed $value): void
    {
        $value = self::clean((string) $value);
        if ($value !== '') {
            $w->writeElement($tag, $value);
        }
    }

    /** Trims and drops characters XML 1.0 cannot hold. */
    public static function clean(string $value): string
    {
        return trim((string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value));
    }

    public static function yes(bool $value): string
    {
        return $value ? 'Yes' : 'No';
    }

    private function writeGroup(XMLWriter $w, AccountGroup $group): void
    {
        $name = $this->groupName($group);
        $parent = $group->parent_id !== null && isset($this->groups[$group->parent_id]) ? $this->groupName($this->groups[$group->parent_id]) : '';
        $w->startElement('GROUP');
        $w->writeAttribute('NAME', $name);
        $w->writeAttribute('ACTION', 'Create');
        self::nameList($w, $name);
        $w->writeElement('PARENT', $parent);
        if ($parent === '') {
            // A primary group's nature: assets and expenses are debit ("deemed positive"); income and expenses are revenue.
            $nature = $group->nature;
            $w->writeElement('ISREVENUE', self::yes(in_array($nature, [GroupNature::Income, GroupNature::Expense], true)));
            $w->writeElement('ISDEEMEDPOSITIVE', self::yes(in_array($nature, [GroupNature::Asset, GroupNature::Expense], true)));
            $w->writeElement('AFFECTSGROSSPROFIT', self::yes((bool) $group->affects_gross_profit));
        }
        $w->writeElement('ISSUBLEDGER', 'No');
        $w->writeElement('ISBILLWISEON', 'No');
        $w->writeElement('ISADDABLE', 'No');
        $w->endElement();
    }

    /** system_keys of the group and its ancestors. @return list<string> */
    private function rootKeys(AccountGroup $group): array
    {
        $keys = [];
        $seen = [];
        for ($g = $group; $g !== null && ! isset($seen[$g->id]); $g = $g->parent_id !== null ? ($this->groups[$g->parent_id] ?? null) : null) {
            $seen[$g->id] = true;
            if ($g->system_key !== null) {
                $keys[] = $g->system_key;
            }
        }

        return $keys;
    }
}
