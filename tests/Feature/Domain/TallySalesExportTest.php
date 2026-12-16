<?php

declare(strict_types=1);

use App\Domain\Accounting\VoucherService;
use App\Domain\Export\TallySalesXml;
use App\Enums\VoucherType;
use App\Filament\App\Resources\SalesInvoices\Pages\ListSalesInvoices;
use App\Models\Company;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/** Sales invoices as a Tally import XML file (module 20): API download, the web button and the XML itself. */
beforeEach(function () {
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user, '24', ['gstin' => '24AAACA1234A1Z5', 'gst_registration_type' => 'regular']);
});

/** Turns the downloaded bytes (UTF-16 LE with BOM) into SimpleXML. Tally's chr(4) marker is not valid XML 1.0, so drop it first. */
function tallyXml(string $bytes): SimpleXMLElement
{
    expect(substr($bytes, 0, 2))->toBe("\xFF\xFE");
    $utf8 = mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16LE');
    expect($utf8)->toContain("\r\n");
    $xml = simplexml_load_string(str_replace('&#4;', '', $utf8), SimpleXMLElement::class, LIBXML_NONET);
    expect($xml)->toBeInstanceOf(SimpleXMLElement::class);

    return $xml;
}

/** @return array<int, SimpleXMLElement> */
function tallyVouchers(SimpleXMLElement $xml): array
{
    return $xml->xpath('//TALLYMESSAGE/VOUCHER') ?: [];
}

function tallyFile(Company $company, string $from = '2026-04-01', string $to = '2027-03-31', string $type = 'Sales'): string
{
    return app(TallySalesXml::class)->file($company, CarbonImmutable::parse($from), CarbonImmutable::parse($to), $type);
}

it('writes intra-state and inter-state invoices that balance, with the masters they use', function () {
    $local = $this->party('Shree Retail');
    $outside = $this->party('Delhi Mart', 'customer', '07');
    $bowl = $this->product('Steel Bowl', '18', '50', '40');
    $bowl->update(['hsn_sac' => '732393']);
    $lid = $this->product('Glass Lid', '12', '50', '40');

    $this->voucher(VoucherType::Sales, ['date' => '2026-05-10', 'party_ledger_id' => $local->id, 'items' => [
        ['product_id' => $bowl->id, 'qty' => '3', 'rate' => '100.50'],
        ['product_id' => $lid->id, 'qty' => '2', 'rate' => '75'],
    ]], $this->user);
    $this->voucher(VoucherType::Sales, ['date' => '2026-06-01', 'party_ledger_id' => $outside->id, 'items' => [
        ['product_id' => $bowl->id, 'qty' => '1', 'rate' => '99.99'],
    ]], $this->user);

    $xml = tallyXml(tallyFile($this->company, type: 'Sales Online'));

    expect((string) $xml->HEADER->TALLYREQUEST)->toBe('Import Data');
    // Masters: unit, both stock items with HSN and rate, the party ledgers and the tax ledgers.
    expect($xml->xpath('//UNIT[@NAME="PCS"]'))->toHaveCount(1);
    expect($xml->xpath('//STOCKITEM[@NAME="Steel Bowl"]//HSNCODE')[0]->__toString())->toBe('732393');
    expect($xml->xpath('//STOCKITEM[@NAME="Glass Lid"]'))->toHaveCount(1);
    expect((string) $xml->xpath('//LEDGER[@NAME="Delhi Mart"]/PARENT')[0])->toBe('Sundry Debtors');
    expect((string) $xml->xpath('//LEDGER[@NAME="Delhi Mart"]/LEDSTATENAME')[0])->toBe('Delhi');
    expect($xml->xpath('//LEDGER[@NAME="Output IGST"]/GSTDUTYHEAD')[0]->__toString())->toBe('Integrated Tax');
    expect($xml->xpath('//LEDGER/OPENINGBALANCE'))->toBe([]);

    $vouchers = tallyVouchers($xml);
    expect($vouchers)->toHaveCount(2);

    foreach ($vouchers as $v) {
        expect((string) $v['VCHTYPE'])->toBe('Sales Online')
            ->and((string) $v->VOUCHERTYPENAME)->toBe('Sales Online')
            ->and((string) $v->VCHENTRYMODE)->toBe('Item Invoice');
        // Inventory amounts plus ledger amounts net to zero, exactly.
        $sum = BigDecimal::zero();
        foreach ($v->xpath('ALLINVENTORYENTRIES.LIST/AMOUNT | LEDGERENTRIES.LIST/AMOUNT') as $a) {
            $sum = $sum->plus((string) $a);
        }
        expect($sum->isZero())->toBeTrue();
        // The party comes first, as a debit (negative), with its bill.
        $party = $v->{'LEDGERENTRIES.LIST'}[0];
        expect((string) $party->ISPARTYLEDGER)->toBe('Yes')
            ->and((string) $party->ISDEEMEDPOSITIVE)->toBe('Yes')
            ->and(BigDecimal::of((string) $party->AMOUNT)->isNegative())->toBeTrue()
            ->and((string) $party->{'BILLALLOCATIONS.LIST'}->BILLTYPE)->toBe('New Ref');
    }

    [$intra, $inter] = $vouchers;
    expect((string) $intra->DATE)->toBe('20260510')
        ->and((string) $intra->PARTYLEDGERNAME)->toBe('Shree Retail')
        ->and((string) $intra->PLACEOFSUPPLY)->toBe('Gujarat')
        ->and((string) $intra->CMPGSTIN)->toBe('24AAACA1234A1Z5');
    $items = $intra->{'ALLINVENTORYENTRIES.LIST'};
    expect($items)->toHaveCount(2);
    expect((string) $items[0]->STOCKITEMNAME)->toBe('Steel Bowl')
        ->and((string) $items[0]->AMOUNT)->toBe('301.50')
        ->and(trim((string) $items[0]->BILLEDQTY))->toBe('3 PCS')
        ->and((string) $items[0]->RATE)->toBe('100.50/PCS')
        ->and((string) $items[0]->{'ACCOUNTINGALLOCATIONS.LIST'}->LEDGERNAME)->toBe('Sales');
    $ledgerNames = array_map('strval', $intra->xpath('LEDGERENTRIES.LIST/LEDGERNAME'));
    expect($ledgerNames)->toContain('Output CGST', 'Output SGST')->not->toContain('Output IGST');

    $interNames = array_map('strval', $inter->xpath('LEDGERENTRIES.LIST/LEDGERNAME'));
    expect($interNames)->toContain('Output IGST')->not->toContain('Output CGST');
    expect((string) $inter->PLACEOFSUPPLY)->toBe('Delhi');
    expect((string) $inter->xpath('LEDGERENTRIES.LIST[LEDGERNAME="Output IGST"]/AMOUNT')[0])->toBe('18.00');
});

it('leaves out cancelled invoices, other vouchers and dates outside the range', function () {
    $party = $this->party('Shree Retail');
    $bowl = $this->product('Steel Bowl', '18', '50', '40');
    $keep = $this->voucher(VoucherType::Sales, ['date' => '2026-05-10', 'party_ledger_id' => $party->id, 'items' => [['product_id' => $bowl->id, 'qty' => '1', 'rate' => '100']]], $this->user);
    $cancelled = $this->voucher(VoucherType::Sales, ['date' => '2026-05-11', 'party_ledger_id' => $party->id, 'items' => [['product_id' => $bowl->id, 'qty' => '1', 'rate' => '100']]], $this->user);
    app(VoucherService::class)->cancel($cancelled, 'Wrong party', $this->user);
    $this->voucher(VoucherType::Sales, ['date' => '2026-07-01', 'party_ledger_id' => $party->id, 'items' => [['product_id' => $bowl->id, 'qty' => '1', 'rate' => '100']]], $this->user);

    $numbers = array_map(fn ($v) => (string) $v->VOUCHERNUMBER, tallyVouchers(tallyXml(tallyFile($this->company, '2026-05-01', '2026-05-31'))));

    expect($numbers)->toBe([$keep->voucher_number]);
});

it('downloads from the API for the company, and refuses another company', function () {
    $party = $this->party('Shree Retail');
    $bowl = $this->product('Steel Bowl', '18', '50', '40');
    $this->voucher(VoucherType::Sales, ['date' => '2026-05-10', 'party_ledger_id' => $party->id, 'items' => [['product_id' => $bowl->id, 'qty' => '1', 'rate' => '100']]], $this->user);
    Sanctum::actingAs($this->user);
    $url = '/api/v1/companies/'.$this->company->id.'/exports/tally-sales';

    $response = $this->get($url.'?from=2026-04-01&to=2027-03-31&voucher_type=Sales%20Online')->assertOk()
        ->assertDownload('Tally-Sales-ABC-Traders-2026-04-01-to-2027-03-31.xml');
    expect($response->headers->get('Content-Type'))->toContain('application/xml');
    $vouchers = tallyVouchers(tallyXml($response->streamedContent()));
    expect($vouchers)->toHaveCount(1)->and((string) $vouchers[0]['VCHTYPE'])->toBe('Sales Online');

    $this->getJson($url.'?from=2026-08-01&to=2026-08-31')->assertStatus(422)->assertJsonValidationErrors('from');
    $this->getJson($url.'?from=2026-08-31&to=2026-08-01')->assertStatus(422)->assertJsonValidationErrors('to');

    $stranger = $this->makeUser();
    Sanctum::actingAs($stranger);
    $this->getJson($url.'?from=2026-04-01&to=2027-03-31')->assertNotFound();
});

it('downloads from the Export to Tally button on the sales invoice list', function () {
    $party = $this->party('Shree Retail');
    $bowl = $this->product('Steel Bowl', '18', '50', '40');
    $this->voucher(VoucherType::Sales, ['date' => '2026-05-10', 'party_ledger_id' => $party->id, 'items' => [['product_id' => $bowl->id, 'qty' => '1', 'rate' => '100']]], $this->user);
    $this->actingAs($this->user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);

    Livewire::test(ListSalesInvoices::class)
        ->callAction('exportTally', ['from' => '2026-04-01', 'to' => '2027-03-31', 'voucher_type' => 'Sales'])
        ->assertFileDownloaded('Tally-Sales-ABC-Traders-2026-04-01-to-2027-03-31.xml');

    Livewire::test(ListSalesInvoices::class)
        ->callAction('exportTally', ['from' => '2026-08-01', 'to' => '2026-08-31', 'voucher_type' => 'Sales'])
        ->assertNotified();
});
