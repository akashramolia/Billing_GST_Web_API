<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\TallySync\MasterReader;
use SimpleXMLElement;

/**
 * Stands in for Tally in tests: keeps masters and vouchers, answers the connector's reads in Tally's XML and takes imports.
 * It follows what is documented about Tally's XML interface; it does not prove how a real Tally behaves.
 */
final class FakeTally
{
    public const GUID = 'co-guid-1';

    /** @var array<string, array<string, array<string, mixed>>> kind => name => {id, alter, xml} */
    public array $masters = ['vchtype' => [], 'group' => [], 'unit' => [], 'item' => [], 'ledger' => []];

    /** @var array<int, array{alter: int, guid: string, remote: ?string, date: string, xml: string}> */
    public array $vouchers = [];

    /** Next import is refused with this line error. */
    public ?string $refuse = null;

    /** Ignore the numbers we send, like a voucher type with automatic numbering. */
    public bool $autoNumber = false;

    private int $id = 100;

    private int $alter = 500;

    public function __construct()
    {
        foreach (['Sales', 'Purchase', 'Receipt', 'Payment', 'Contra', 'Journal', 'Credit Note', 'Debit Note', 'Stock Journal'] as $t) {
            $this->master('vchtype', $t, "<PARENT>{$t}</PARENT><NUMBERINGMETHOD>Automatic</NUMBERINGMETHOD>");
        }
        $this->master('unit', 'Nos', '<ISSIMPLEUNIT>Yes</ISSIMPLEUNIT>');
        $this->ledger('Cash', 'Cash-in-Hand', '-5000.00');
        $this->ledger('Profit & Loss A/c', '&#4; Primary');
        $this->ledger('HDFC Bank', 'Bank Accounts');
        $this->ledger('Sales @ 18%', 'Sales Accounts');
        $this->ledger('Sales @ 5%', 'Sales Accounts');
        $this->ledger('Purchase A/c', 'Purchase Accounts');
        foreach (['CGST' => 'Central Tax', 'SGST' => 'State Tax', 'IGST' => 'Integrated Tax'] as $l => $head) {
            $this->ledger($l, 'Duties &amp; Taxes', '0', "<TAXTYPE>GST</TAXTYPE><GSTDUTYHEAD>{$head}</GSTDUTYHEAD>");
        }
        $this->ledger('Rounded Off', 'Indirect Expenses');
        $this->master('group', 'Debtors - Surat', '<PARENT>Sundry Debtors</PARENT><ISDEEMEDPOSITIVE>Yes</ISDEEMEDPOSITIVE>');
        $this->ledger('Balaji Wafers', 'Debtors - Surat', '-1000.00', '<ISBILLWISEON>Yes</ISBILLWISEON><LEDSTATENAME>Gujarat</LEDSTATENAME><LEDGERMOBILE>9876543210</LEDGERMOBILE>');
        $this->ledger('Shree Traders', 'Sundry Creditors', '0', '<ISBILLWISEON>Yes</ISBILLWISEON><LEDSTATENAME>Gujarat</LEDSTATENAME>');
        $this->item('Chair', '18');
        $this->item('Rice', '5');
    }

    public function master(string $kind, string $name, string $xml): void
    {
        $this->masters[$kind][$name] = ['id' => $this->masters[$kind][$name]['id'] ?? ++$this->id, 'alter' => ++$this->alter, 'xml' => $xml];
    }

    public function ledger(string $name, string $parent, string $opening = '0', string $more = ''): void
    {
        $this->master('ledger', $name, '<PARENT>'.htmlspecialchars($parent, ENT_XML1, double_encode: false)."</PARENT><OPENINGBALANCE>{$opening}</OPENINGBALANCE>{$more}");
    }

    public function item(string $name, string $rate, string $opening = ''): void
    {
        $this->master('item', $name, "<BASEUNITS>Nos</BASEUNITS><GSTTYPEOFSUPPLY>Goods</GSTTYPEOFSUPPLY>{$opening}<GSTDETAILS.LIST><HSNCODE>9401</HSNCODE><STATEWISEDETAILS.LIST><RATEDETAILS.LIST><GSTRATEDUTYHEAD>IGST</GSTRATEDUTYHEAD><GSTRATE> {$rate}</GSTRATE></RATEDETAILS.LIST></STATEWISEDETAILS.LIST></GSTDETAILS.LIST>");
    }

    /**
     * @param  array<string, string>  $ledgers  name => amount, debit negative
     * @param  array<string, array{0: string, 1: string, 2: string, 3: string, 4: string}>  $items  name => qty, rate, amount, ledger, GST rate
     */
    public function voucher(string $type, string $number, string $date, array $ledgers, ?string $party = null, array $items = [], string $more = '', ?int $id = null, array $bills = []): int
    {
        $e = fn (string $s) => htmlspecialchars($s, ENT_XML1);
        $xml = "<DATE TYPE=\"Date\">{$date}</DATE><VOUCHERTYPENAME>{$e($type)}</VOUCHERTYPENAME><VOUCHERNUMBER>{$e($number)}</VOUCHERNUMBER>".($party !== null ? "<PARTYLEDGERNAME>{$e($party)}</PARTYLEDGERNAME>" : '').$more;
        foreach ($items as $name => [$qty, $rate, $amount, $ledger, $gst]) {
            $xml .= "<ALLINVENTORYENTRIES.LIST><STOCKITEMNAME>{$e($name)}</STOCKITEMNAME><RATE>{$rate}/Nos</RATE><AMOUNT>{$amount}</AMOUNT><ACTUALQTY> {$qty}</ACTUALQTY><BILLEDQTY> {$qty}</BILLEDQTY>"
                ."<ACCOUNTINGALLOCATIONS.LIST><LEDGERNAME>{$e($ledger)}</LEDGERNAME><AMOUNT>{$amount}</AMOUNT></ACCOUNTINGALLOCATIONS.LIST>"
                ."<RATEDETAILS.LIST><GSTRATEDUTYHEAD>IGST</GSTRATEDUTYHEAD><GSTRATE> {$gst}</GSTRATE></RATEDETAILS.LIST></ALLINVENTORYENTRIES.LIST>";
        }
        foreach ($ledgers as $name => $amount) {
            $xml .= "<ALLLEDGERENTRIES.LIST><LEDGERNAME>{$e($name)}</LEDGERNAME><ISPARTYLEDGER>".($name === $party ? 'Yes' : 'No')."</ISPARTYLEDGER><AMOUNT>{$amount}</AMOUNT>";
            foreach ($bills[$name] ?? [] as [$billType, $bill, $part]) {
                $xml .= "<BILLALLOCATIONS.LIST><NAME>{$e($bill)}</NAME><BILLTYPE>{$billType}</BILLTYPE><AMOUNT>{$part}</AMOUNT></BILLALLOCATIONS.LIST>";
            }
            $xml .= '</ALLLEDGERENTRIES.LIST>';
        }

        return $this->put($id, $date, null, $xml);
    }

    private function put(?int $id, string $date, ?string $remote, string $xml): int
    {
        $id ??= ++$this->id;
        $this->vouchers[$id] = ['alter' => ++$this->alter, 'guid' => self::GUID.'-'.dechex($id), 'remote' => $remote ?? $this->vouchers[$id]['remote'] ?? null, 'date' => $date, 'xml' => $xml];

        return $id;
    }

    /** @param array<string, mixed> $r */
    public function export(array $r): string
    {
        $out = '';
        $after = $r['after_alter_id'] ?? 0;
        if ($r['kind'] === 'voucher') {
            foreach ($this->vouchers as $id => $v) {
                $in = isset($r['ids']) ? in_array($id, $r['ids'], true) : $v['date'] >= str_replace('-', '', $r['from']) && $v['date'] <= str_replace('-', '', $r['to']);
                if ($in && $v['alter'] > $after) {
                    $out .= '<VOUCHER'.($v['remote'] !== null ? " REMOTEID=\"{$v['remote']}\"" : '')."><GUID>{$v['guid']}</GUID><MASTERID> {$id}</MASTERID><ALTERID> {$v['alter']}</ALTERID>{$v['xml']}</VOUCHER>";
                }
            }
        } else {
            $tag = MasterReader::TAGS[$r['kind']];
            foreach ($this->masters[$r['kind']] as $name => $m) {
                if ($m['alter'] > $after) {
                    $out .= "<{$tag} NAME=\"".htmlspecialchars($name, ENT_XML1)."\"><GUID>m-{$m['id']}</GUID><MASTERID> {$m['id']}</MASTERID><ALTERID> {$m['alter']}</ALTERID>{$m['xml']}</{$tag}>";
                }
            }
        }

        return "<ENVELOPE><BODY><DATA><COLLECTION>{$out}</COLLECTION></DATA></BODY></ENVELOPE>";
    }

    /** @param list<array{kind: string, xml: string}> $parts @return list<array<string, mixed>> */
    public function import(array $parts): array
    {
        return array_map(function (array $part): array {
            if ($part['kind'] === 'voucher' && $this->refuse !== null) {
                [$error, $this->refuse] = [$this->refuse, null];

                return ['created' => 0, 'errors' => 1, 'line_errors' => [$error]];
            }
            $a = ['created' => 0, 'altered' => 0, 'cancelled' => 0, 'errors' => 0, 'line_errors' => []];
            $xml = new SimpleXMLElement('<R xmlns:UDF="TallyUDF">'.str_replace('&#4;', '', $part['xml']).'</R>');
            foreach ($xml->TALLYMESSAGE as $m) {
                foreach ($m->children() as $tag => $el) {
                    if ($tag !== 'VOUCHER') {
                        $kind = array_search($tag, MasterReader::TAGS, true);
                        if (isset($this->masters[$kind][(string) $el['NAME']])) {
                            continue;
                        }
                        $this->master($kind, (string) $el['NAME'], $this->inner($el));
                        $a['created']++;

                        continue;
                    }
                    if ((string) $el['ACTION'] === 'Cancel') {
                        $id = (int) $el['TAGVALUE'];
                        $this->put($id, $this->vouchers[$id]['date'], null, $this->vouchers[$id]['xml'].'<ISCANCELLED>Yes</ISCANCELLED>');
                        $a['cancelled']++;

                        continue;
                    }
                    foreach ($el->xpath('.//LEDGERNAME') as $l) {
                        if (! isset($this->masters['ledger'][(string) $l])) {
                            $a['errors']++;
                            $a['line_errors'][] = "Ledger '{$l}' does not exist!";
                        }
                    }
                    if (! isset($this->masters['vchtype'][(string) $el['VCHTYPE']])) {
                        $a['errors']++;
                        $a['line_errors'][] = 'Voucher type does not exist!';
                    }
                    if ($a['errors'] > 0) {
                        continue;
                    }
                    $remote = (string) $el['REMOTEID'];
                    $id = null;
                    foreach ($this->vouchers as $vid => $v) {
                        $id = $v['remote'] === $remote ? $vid : $id;
                    }
                    if ($this->autoNumber) {
                        $el->VOUCHERNUMBER = '77';
                    }
                    unset($el->GUID);
                    $a[$id === null ? 'created' : 'altered']++;
                    $a['last_voucher_id'] = $this->put($id, (string) $el->DATE, $remote, $this->inner($el));
                }
            }

            return $a;
        }, $parts);
    }

    private function inner(SimpleXMLElement $el): string
    {
        return implode('', array_map(fn ($c) => $c->asXML(), iterator_to_array($el->children(), false)));
    }
}
