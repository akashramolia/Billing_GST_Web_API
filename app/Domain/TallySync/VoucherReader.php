<?php

declare(strict_types=1);

namespace App\Domain\TallySync;

use App\Support\Money;
use Brick\Math\BigDecimal;
use SimpleXMLElement;

/**
 * One Tally VOUCHER as a plain array, whatever view it was entered in. Amounts are signed the way Tally signs them:
 * debit negative, credit positive. `entries` always holds every ledger of the voucher, so it adds up to zero.
 *
 * @phpstan-type Bill array{name: ?string, type: string, amount: string}
 * @phpstan-type Entry array{ledger: string, amount: string, party: bool, bills: list<Bill>, mode: ?string, cheque_no: ?string, cheque_date: ?string}
 * @phpstan-type Item array{name: string, description: ?string, quantities: list<array{0: string, 1: ?string}>, rate: ?string, discount: string, amount: string, ledger: ?string, hsn: ?string, gst_rate: ?string}
 * @phpstan-type TallyVoucher array{guid: string, id: int, alter_id: int, remote_id: ?string, type: string, date: ?string, number: string, reference: ?string, reference_date: ?string, cancelled: bool, optional: bool, party: ?string, buyer: ?string, gstin: ?string, state: ?string, place_of_supply: ?string, address: ?string, pincode: ?string, narration: ?string, credit_days: ?int, entries: list<Entry>, items: list<Item>, balanced: bool}
 */
final class VoucherReader
{
    /** Fields asked from Tally for every voucher. */
    public const FIELDS = [
        'GUID', 'MasterID', 'AlterID', 'RemoteID', 'Date', 'VoucherTypeName', 'VoucherNumber', 'Reference', 'ReferenceDate',
        'PartyLedgerName', 'PartyName', 'PartyMailingName', 'BasicBuyerName', 'PartyGSTIN', 'StateName', 'PlaceOfSupply', 'PartyPincode',
        'Address', 'BasicBuyerAddress', 'Narration', 'IsCancelled', 'IsOptional', 'IsInvoice',
        'AllLedgerEntries.LedgerName', 'AllLedgerEntries.Amount', 'AllLedgerEntries.IsPartyLedger',
        'AllLedgerEntries.BillAllocations.Name', 'AllLedgerEntries.BillAllocations.BillType', 'AllLedgerEntries.BillAllocations.Amount',
        'AllLedgerEntries.BillAllocations.BillCreditPeriod',
        'AllLedgerEntries.BankAllocations.TransactionType', 'AllLedgerEntries.BankAllocations.InstrumentNumber', 'AllLedgerEntries.BankAllocations.InstrumentDate',
        'AllInventoryEntries.StockItemName', 'AllInventoryEntries.BilledQty', 'AllInventoryEntries.ActualQty', 'AllInventoryEntries.Rate',
        'AllInventoryEntries.Discount', 'AllInventoryEntries.Amount', 'AllInventoryEntries.GSTHSNName', 'AllInventoryEntries.BasicUserDescription',
        'AllInventoryEntries.AccountingAllocations.LedgerName', 'AllInventoryEntries.AccountingAllocations.Amount',
        'AllInventoryEntries.RateDetails.GSTRateDutyHead', 'AllInventoryEntries.RateDetails.GSTRate',
    ];

    /** Enough to see what was added, changed or deleted, without the contents. */
    public const INDEX_FIELDS = ['GUID', 'MasterID', 'AlterID', 'Date'];

    /** @return TallyVoucher */
    public static function read(SimpleXMLElement $v): array
    {
        $party = TallyXml::first($v, 'PARTYLEDGERNAME', 'PARTYNAME');
        [$items, $allocations] = self::items($v);
        $entries = self::entries($v, $party);

        // An invoice may list its sales ledger only inside the item lines: add those until debit = credit.
        $sum = Money::sum(array_column($entries, 'amount'));
        if (! $sum->isZero() && $allocations !== []) {
            foreach ($allocations as $ledger => $amount) {
                $entries[] = self::entry((string) $ledger, Money::str($amount));
            }
            $sum = Money::sum(array_column($entries, 'amount'));
        }

        $creditDays = null;
        foreach ($v->xpath('.//BILLCREDITPERIOD') ?: [] as $period) {
            if (preg_match('/^\s*(\d{1,4})\s*Days?/i', (string) $period, $m)) {
                $creditDays = (int) $m[1];
                break;
            }
        }

        return [
            'guid' => (string) TallyXml::text($v, 'GUID'),
            'id' => TallyXml::int($v, 'MASTERID'),
            'alter_id' => TallyXml::int($v, 'ALTERID'),
            'remote_id' => TallyXml::tidy((string) ($v['REMOTEID'] ?? '')) ?? TallyXml::text($v, 'REMOTEID'),
            'type' => TallyXml::text($v, 'VOUCHERTYPENAME') ?? (string) ($v['VCHTYPE'] ?? ''),
            'date' => TallyXml::date(TallyXml::text($v, 'DATE')),
            'number' => TallyXml::text($v, 'VOUCHERNUMBER') ?? '',
            'reference' => TallyXml::text($v, 'REFERENCE'),
            'reference_date' => TallyXml::date(TallyXml::text($v, 'REFERENCEDATE')),
            'cancelled' => TallyXml::yes($v, 'ISCANCELLED'),
            'optional' => TallyXml::yes($v, 'ISOPTIONAL'),
            'party' => $party,
            'buyer' => TallyXml::first($v, 'PARTYMAILINGNAME', 'BASICBUYERNAME', 'PARTYNAME'),
            'gstin' => TallyXml::text($v, 'PARTYGSTIN'),
            'state' => TallyXml::text($v, 'STATENAME'),
            'place_of_supply' => TallyXml::text($v, 'PLACEOFSUPPLY'),
            'address' => TallyXml::lines($v, './ADDRESS.LIST/ADDRESS | ./BASICBUYERADDRESS.LIST/BASICBUYERADDRESS'),
            'pincode' => TallyXml::digits(TallyXml::text($v, 'PARTYPINCODE')),
            'narration' => TallyXml::text($v, 'NARRATION'),
            'credit_days' => $creditDays,
            'entries' => $entries,
            'items' => $items,
            'balanced' => $sum->isZero(),
        ];
    }

    /**
     * What a voucher says, without who changed it when: the same hash means nothing the books care about changed.
     *
     * @param  TallyVoucher  $v
     */
    public static function hash(array $v): string
    {
        unset($v['alter_id'], $v['id'], $v['guid'], $v['remote_id']);

        return sha1((string) json_encode($v));
    }

    /** @return list<Entry> */
    private static function entries(SimpleXMLElement $v, ?string $party): array
    {
        $out = [];
        foreach (['ALLLEDGERENTRIES.LIST', 'LEDGERENTRIES.LIST'] as $tag) {
            foreach ($v->{$tag} as $le) {
                $name = TallyXml::text($le, 'LEDGERNAME');
                $amount = TallyXml::amount(TallyXml::text($le, 'AMOUNT'));
                if ($name === null || $amount === null || Money::of($amount)->isZero()) {
                    continue;
                }
                $bank = $le->{'BANKALLOCATIONS.LIST'}[0] ?? null;
                $out[] = [
                    'ledger' => $name,
                    'amount' => Money::str($amount),
                    'party' => TallyXml::yes($le, 'ISPARTYLEDGER') || ($party !== null && TallyXml::key($name) === TallyXml::key($party)),
                    'bills' => self::bills($le),
                    'mode' => $bank !== null ? TallyXml::text($bank, 'TRANSACTIONTYPE') : null,
                    'cheque_no' => $bank !== null ? TallyXml::text($bank, 'INSTRUMENTNUMBER') : null,
                    'cheque_date' => $bank !== null ? TallyXml::date(TallyXml::text($bank, 'INSTRUMENTDATE')) : null,
                ];
            }
            // Both lists together would count every ledger twice.
            if ($out !== []) {
                break;
            }
        }

        return $out;
    }

    /** @return Entry */
    private static function entry(string $ledger, string $amount): array
    {
        return ['ledger' => $ledger, 'amount' => $amount, 'party' => false, 'bills' => [], 'mode' => null, 'cheque_no' => null, 'cheque_date' => null];
    }

    /** @return list<Bill> */
    private static function bills(SimpleXMLElement $entry): array
    {
        $out = [];
        foreach ($entry->{'BILLALLOCATIONS.LIST'} as $b) {
            $amount = TallyXml::amount(TallyXml::text($b, 'AMOUNT'));
            if ($amount !== null && ! Money::of($amount)->isZero()) {
                $out[] = ['name' => TallyXml::text($b, 'NAME'), 'type' => TallyXml::text($b, 'BILLTYPE') ?? 'On Account', 'amount' => Money::str($amount)];
            }
        }

        return $out;
    }

    /** @return array{0: list<Item>, 1: array<string, BigDecimal>} item lines, and their amounts per sales/purchase ledger */
    private static function items(SimpleXMLElement $v): array
    {
        $items = [];
        $perLedger = [];
        $lists = [];
        foreach (['ALLINVENTORYENTRIES.LIST', 'INVENTORYENTRIES.LIST'] as $tag) {
            foreach ($v->{$tag} as $ie) {
                $lists[] = [$ie, null];
            }
            if ($lists !== []) {
                break;
            }
        }
        if ($lists === []) {
            // Entered "as voucher": the items sit inside the sales or purchase ledger's own entry.
            foreach (['ALLLEDGERENTRIES.LIST', 'LEDGERENTRIES.LIST'] as $tag) {
                foreach ($v->{$tag} as $le) {
                    foreach ($le->{'INVENTORYALLOCATIONS.LIST'} as $ie) {
                        $lists[] = [$ie, TallyXml::text($le, 'LEDGERNAME')];
                    }
                }
                if ($lists !== []) {
                    break;
                }
            }
        }

        foreach ($lists as [$ie, $ledger]) {
            $name = TallyXml::text($ie, 'STOCKITEMNAME');
            if ($name === null) {
                continue;
            }
            $quantities = TallyXml::quantities(TallyXml::first($ie, 'BILLEDQTY', 'ACTUALQTY'));
            $amount = TallyXml::amount(TallyXml::text($ie, 'AMOUNT')) ?? '0';
            foreach ($ie->{'ACCOUNTINGALLOCATIONS.LIST'} as $aa) {
                $to = TallyXml::text($aa, 'LEDGERNAME');
                $part = TallyXml::amount(TallyXml::text($aa, 'AMOUNT'));
                if ($to !== null && $part !== null) {
                    $ledger ??= $to;
                    $perLedger[$to] = ($perLedger[$to] ?? BigDecimal::zero())->plus(Money::of($part));
                }
            }
            $items[] = [
                'name' => $name,
                'description' => TallyXml::lines($ie, './/BASICUSERDESCRIPTION'),
                // Two when the item has an alternate unit: "2 Box = 24 Nos".
                'quantities' => $quantities,
                'rate' => TallyXml::rate(TallyXml::text($ie, 'RATE')),
                'discount' => ltrim(TallyXml::amount(TallyXml::text($ie, 'DISCOUNT')) ?? '0', '-'),
                'amount' => Money::str($amount),
                'ledger' => $ledger,
                'hsn' => TallyXml::digits(TallyXml::first($ie, 'GSTHSNNAME', 'HSNCODE')),
                'gst_rate' => self::gstRate($ie),
            ];
        }

        return [$items, $perLedger];
    }

    /** The IGST rate on the line, which is the item's full GST rate. */
    public static function gstRate(SimpleXMLElement $el): ?string
    {
        foreach ($el->xpath('.//RATEDETAILS.LIST') ?: [] as $r) {
            $head = mb_strtolower(trim((string) $r->GSTRATEDUTYHEAD));
            if (in_array($head, ['igst', 'integrated tax'], true)) {
                return TallyXml::amount(trim((string) $r->GSTRATE));
            }
        }

        return null;
    }
}
