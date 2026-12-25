<?php

declare(strict_types=1);

namespace App\Domain\TallySync;

use App\Support\Money;
use Brick\Math\RoundingMode;
use SimpleXMLElement;

/** Tally's masters (groups, units, ledgers, stock items, voucher types) as plain arrays. */
final class MasterReader
{
    /** What is asked from Tally per master, in the order they are needed. link kind => [Tally object, fields] */
    public const KINDS = [
        'vchtype' => ['VoucherType', ['GUID', 'MasterID', 'AlterID', 'Name', 'Parent', 'NumberingMethod', 'IsActive']],
        'group' => ['Group', ['GUID', 'MasterID', 'AlterID', 'Name', 'Parent', 'IsRevenue', 'IsDeemedPositive', 'AffectsGrossProfit']],
        'unit' => ['Unit', ['GUID', 'MasterID', 'AlterID', 'Name', 'OriginalName', 'IsSimpleUnit', 'BaseUnits', 'DecimalPlaces']],
        'item' => ['StockItem', [
            'GUID', 'MasterID', 'AlterID', 'Name', 'Parent', 'BaseUnits', 'GSTTypeofSupply', 'OpeningBalance', 'OpeningRate', 'OpeningValue',
            'HSNDetails.HSNCode', 'GSTDetails.HSNCode', 'GSTDetails.ApplicableFrom', 'GSTDetails.StatewiseDetails.RateDetails.GSTRateDutyHead', 'GSTDetails.StatewiseDetails.RateDetails.GSTRate',
        ]],
        'ledger' => ['Ledger', [
            'GUID', 'MasterID', 'AlterID', 'Name', 'Parent', 'OpeningBalance', 'IsBillWiseOn', 'PartyGSTIN', 'LedStateName', 'StateName', 'Pincode',
            'LedgerMobile', 'LedgerPhone', 'Email', 'IncomeTaxNumber', 'Address', 'BillCreditPeriod', 'TaxType', 'GSTDutyHead', 'BankDetails', 'IFSCode',
            'LedGSTRegDetails.GSTIN', 'LedGSTRegDetails.PlaceOfSupply', 'LedMailingDetails.Address', 'LedMailingDetails.State', 'LedMailingDetails.Pincode',
        ]],
    ];

    /** The element name Tally uses for each kind. */
    public const TAGS = ['vchtype' => 'VOUCHERTYPE', 'group' => 'GROUP', 'unit' => 'UNIT', 'item' => 'STOCKITEM', 'ledger' => 'LEDGER'];

    /** @return array<string, mixed> guid, id, alter_id, name and the kind's own fields */
    public static function read(string $kind, SimpleXMLElement $m): array
    {
        $name = TallyXml::tidy((string) ($m['NAME'] ?? '')) ?? TallyXml::text($m, 'NAME') ?? TallyXml::lines($m, './LANGUAGENAME.LIST/NAME.LIST/NAME[1]') ?? '';
        $base = [
            'guid' => (string) TallyXml::text($m, 'GUID'),
            'id' => TallyXml::int($m, 'MASTERID'),
            'alter_id' => TallyXml::int($m, 'ALTERID'),
            'name' => $name,
            'parent' => self::parent(TallyXml::text($m, 'PARENT')),
        ];

        return $base + match ($kind) {
            'vchtype' => ['numbering' => TallyXml::text($m, 'NUMBERINGMETHOD')],
            'group' => [
                'revenue' => TallyXml::yes($m, 'ISREVENUE'),
                'debit' => TallyXml::yes($m, 'ISDEEMEDPOSITIVE'),
                'gross_profit' => TallyXml::yes($m, 'AFFECTSGROSSPROFIT'),
            ],
            'unit' => [
                'formal_name' => TallyXml::text($m, 'ORIGINALNAME'),
                'decimals' => min(4, TallyXml::int($m, 'DECIMALPLACES')),
            ],
            'item' => self::item($m),
            'ledger' => self::ledger($m),
            default => [],
        };
    }

    /** @return array<string, mixed> */
    private static function item(SimpleXMLElement $m): array
    {
        $qty = TallyXml::quantities(TallyXml::text($m, 'OPENINGBALANCE'))[0][0] ?? null;
        $negative = str_starts_with((string) TallyXml::text($m, 'OPENINGBALANCE'), '-');
        $value = ltrim((string) TallyXml::amount(TallyXml::text($m, 'OPENINGVALUE')), '-');
        $rate = null;
        if ($qty !== null && ! $negative && Money::of($qty)->isPositive()) {
            $rate = $value !== '' ? (string) Money::of($value)->dividedBy(Money::of($qty), 4, RoundingMode::HalfUp) : TallyXml::rate(TallyXml::text($m, 'OPENINGRATE'));
        }
        // GST details are kept by date: the last one applies now.
        $gstRate = null;
        $hsn = TallyXml::digits(TallyXml::tidy((string) (self::last($m, './HSNDETAILS.LIST/HSNCODE') ?? '')));
        foreach ($m->{'GSTDETAILS.LIST'} as $g) {
            $gstRate = VoucherReader::gstRate($g) ?? $gstRate;
            $hsn ??= TallyXml::digits(TallyXml::text($g, 'HSNCODE'));
        }
        $unit = TallyXml::text($m, 'BASEUNITS');

        return [
            'unit' => $unit !== null && strcasecmp($unit, 'Not Applicable') === 0 ? null : $unit,
            'service' => stripos((string) TallyXml::text($m, 'GSTTYPEOFSUPPLY'), 'service') === 0,
            'hsn' => $hsn,
            'gst_rate' => $gstRate,
            'opening_qty' => $negative || $qty === null ? '0' : $qty,
            'opening_rate' => $rate ?? '0',
        ];
    }

    /** @return array<string, mixed> */
    private static function ledger(SimpleXMLElement $m): array
    {
        return [
            'opening' => Money::str(TallyXml::amount(TallyXml::text($m, 'OPENINGBALANCE')) ?? '0'),
            'bill_wise' => TallyXml::yes($m, 'ISBILLWISEON'),
            'gstin' => TallyXml::text($m, 'PARTYGSTIN') ?? TallyXml::tidy((string) (self::last($m, './LEDGSTREGDETAILS.LIST/GSTIN') ?? '')),
            'state' => TallyXml::first($m, 'LEDSTATENAME', 'STATENAME')
                ?? TallyXml::tidy((string) (self::last($m, './LEDMAILINGDETAILS.LIST/STATE') ?? ''))
                ?? TallyXml::tidy((string) (self::last($m, './LEDGSTREGDETAILS.LIST/PLACEOFSUPPLY') ?? '')),
            'pincode' => TallyXml::digits(TallyXml::text($m, 'PINCODE') ?? TallyXml::tidy((string) (self::last($m, './LEDMAILINGDETAILS.LIST/PINCODE') ?? ''))),
            'mobile' => TallyXml::first($m, 'LEDGERMOBILE', 'LEDGERPHONE'),
            'email' => TallyXml::text($m, 'EMAIL'),
            'pan' => TallyXml::text($m, 'INCOMETAXNUMBER'),
            'address' => TallyXml::lines($m, './ADDRESS.LIST/ADDRESS', "\n") ?? TallyXml::lines($m, './LEDMAILINGDETAILS.LIST[last()]/ADDRESS.LIST/ADDRESS', "\n"),
            'credit_days' => preg_match('/^(\d{1,4})\s*Days?/i', (string) TallyXml::text($m, 'BILLCREDITPERIOD'), $d) ? (int) $d[1] : null,
            'bank_account_no' => TallyXml::text($m, 'BANKDETAILS'),
            'ifsc' => TallyXml::text($m, 'IFSCODE'),
            'tax_head' => self::taxHead($m),
        ];
    }

    private static function last(SimpleXMLElement $m, string $xpath): ?SimpleXMLElement
    {
        $all = $m->xpath($xpath) ?: [];

        return $all === [] ? null : end($all);
    }

    /** cgst, sgst or igst when this is a GST tax ledger; null for any other ledger. */
    private static function taxHead(SimpleXMLElement $m): ?string
    {
        if (strcasecmp((string) TallyXml::text($m, 'TAXTYPE'), 'GST') === 0) {
            return self::headIn((string) TallyXml::text($m, 'GSTDUTYHEAD'));
        }
        $name = (string) TallyXml::tidy((string) ($m['NAME'] ?? ''));
        // Older companies have plain ledgers called "CGST 9%". "CGST Payable" and the like are something else.
        $plain = ! preg_match('/payable|cash|ledger|late|interest|penal|fee|rcm|reverse|refund|liabilit/i', $name);

        return $plain && strcasecmp((string) TallyXml::text($m, 'PARENT'), 'Duties & Taxes') === 0 ? self::headIn($name) : null;
    }

    /** The GST head a name or duty head stands for. */
    public static function headIn(string $text): ?string
    {
        return match (true) {
            (bool) preg_match('/\bcess\b/i', $text) => null,
            (bool) preg_match('/(\b|_)igst(\b|_)|integrated tax/i', $text) => 'igst',
            (bool) preg_match('/(\b|_)cgst(\b|_)|central tax/i', $text) => 'cgst',
            (bool) preg_match('/(\b|_)(s|ut)gst(\b|_)|state tax|union territory tax/i', $text) => 'sgst',
            default => null,
        };
    }

    /** Tally writes the top of the tree as "Primary". */
    private static function parent(?string $parent): ?string
    {
        return $parent === null || strcasecmp($parent, 'Primary') === 0 ? null : $parent;
    }
}
