<?php

declare(strict_types=1);

use App\Domain\Accounting\VoucherNumberService;
use App\Domain\Exceptions\DomainException;
use App\Domain\Export\TallySalesXml;
use App\Domain\Import\SalesXmlImporter;
use App\Domain\Import\TallyXmlReader;
use App\Enums\VoucherType;
use App\Filament\App\Pages\ImportSalesXml;
use App\Filament\App\Resources\SalesInvoices\Pages\ListSalesInvoices;
use App\Models\Company;
use App\Models\Import;
use App\Models\Ledger;
use App\Models\Product;
use App\Models\Voucher;
use App\Models\VoucherSeries;
use App\Support\Tenancy\CurrentCompany;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/**
 * Sales bills from an accounting-software XML export (T-217, Akash 24 Dec). The fixture is written the way
 * Tally writes it: UTF-16 LE with BOM, CRLF, the &#4; marker and a raw chr(5) inside STATKEY. All names are made up.
 */
beforeEach(function () {
    Storage::fake('local');
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user, '24', ['gstin' => '24AAACA1234A1Z5', 'gst_registration_type' => 'regular']);
});

/**
 * One voucher in Tally's layout. $items: [name, qty, unit, rate, amount, hsn, gst%, description?].
 *
 * @param  list<array{0:string,1:string,2:string,3:string,4:string,5:string,6:string,7?:string}>  $items
 * @param  array<string, string>  $ledgers  name => amount (Tally sign: credit positive)
 */
function xmlVoucher(string $number, string $date, string $party, ?string $gstin, string $state, array $items, array $ledgers, string $total, string $type = 'Sales', bool $cancelled = false): string
{
    $x = '<VOUCHER REMOTEID="r-'.$number.'" VCHTYPE="'.$type.'" ACTION="Create" OBJVIEW="Invoice Voucher View">'
        .'<DATE>'.str_replace('-', '', $date).'</DATE><STATENAME>'.$state.'</STATENAME>'
        .($gstin ? '<PARTYGSTIN>'.$gstin.'</PARTYGSTIN>' : '').'<PLACEOFSUPPLY>'.$state.'</PLACEOFSUPPLY>'
        .'<VOUCHERTYPENAME>'.$type.'</VOUCHERTYPENAME><PARTYNAME>'.htmlspecialchars($party).'</PARTYNAME>'
        .'<PARTYLEDGERNAME>'.htmlspecialchars($party).'</PARTYLEDGERNAME><VOUCHERNUMBER>'.$number.'</VOUCHERNUMBER>'
        .'<CSTFORMISSUETYPE>&#4; Not Applicable</CSTFORMISSUETYPE><ISCANCELLED>'.($cancelled ? 'Yes' : 'No').'</ISCANCELLED>'
        .'<ADDRESS.LIST TYPE="String"><ADDRESS>Plot 4, GIDC</ADDRESS><ADDRESS>Rajkot</ADDRESS></ADDRESS.LIST><PARTYPINCODE>360004</PARTYPINCODE>'
        ."<GST.LIST><STAT.LIST><STATKEY>2026\x05Outward\x05{$number}</STATKEY></STAT.LIST></GST.LIST>";
    foreach ($items as $i) {
        $x .= '<ALLINVENTORYENTRIES.LIST>'
            .(isset($i[7]) ? '<BASICUSERDESCRIPTION.LIST TYPE="String"><BASICUSERDESCRIPTION>'.$i[7].'</BASICUSERDESCRIPTION></BASICUSERDESCRIPTION.LIST>' : '')
            .'<STOCKITEMNAME>'.htmlspecialchars($i[0]).'</STOCKITEMNAME><GSTHSNNAME>'.$i[5].'</GSTHSNNAME>'
            .'<RATE>'.$i[3].'/'.$i[2].'</RATE><AMOUNT>'.$i[4].'</AMOUNT><ACTUALQTY> '.$i[1].' '.$i[2].'</ACTUALQTY><BILLEDQTY> '.$i[1].' '.$i[2].'</BILLEDQTY>'
            .'<ACCOUNTINGALLOCATIONS.LIST><LEDGERNAME>Sales GST</LEDGERNAME><AMOUNT>'.$i[4].'</AMOUNT></ACCOUNTINGALLOCATIONS.LIST>'
            .'<RATEDETAILS.LIST><GSTRATEDUTYHEAD>CGST</GSTRATEDUTYHEAD><GSTRATE> '.($i[6] / 2).'</GSTRATE></RATEDETAILS.LIST>'
            .'<RATEDETAILS.LIST><GSTRATEDUTYHEAD>IGST</GSTRATEDUTYHEAD><GSTRATE> '.$i[6].'</GSTRATE></RATEDETAILS.LIST>'
            .'</ALLINVENTORYENTRIES.LIST>';
    }
    $x .= '<LEDGERENTRIES.LIST><LEDGERNAME>'.htmlspecialchars($party).'</LEDGERNAME><ISPARTYLEDGER>Yes</ISPARTYLEDGER><AMOUNT>-'.$total.'</AMOUNT></LEDGERENTRIES.LIST>';
    foreach ($ledgers as $name => $amount) {
        $x .= '<LEDGERENTRIES.LIST><LEDGERNAME>'.$name.'</LEDGERNAME><ISPARTYLEDGER>No</ISPARTYLEDGER><AMOUNT>'.$amount.'</AMOUNT></LEDGERENTRIES.LIST>';
    }

    return $x.'</VOUCHER>';
}

/** Wraps vouchers in Tally's envelope and encodes it as Tally does. */
function tallyEnvelope(string ...$vouchers): string
{
    $xml = "<ENVELOPE>\r\n <HEADER><TALLYREQUEST>Import Data</TALLYREQUEST></HEADER>\r\n <BODY><IMPORTDATA><REQUESTDATA>\r\n";
    foreach ($vouchers as $v) {
        $xml .= '<TALLYMESSAGE xmlns:UDF="TallyUDF">'.$v."</TALLYMESSAGE>\r\n";
    }
    $xml .= "</REQUESTDATA></IMPORTDATA></BODY>\r\n</ENVELOPE>\r\n";

    return "\xFF\xFE".mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8');
}

/** Two local service bills (one with round-off kept from the file) and one inter-state goods bill. */
function sampleXml(): string
{
    return tallyEnvelope(
        xmlVoucher('AB/02', '2026-04-01', 'Kiran Tool Works', '24AAPFU0939F1Z1', 'Gujarat', [
            ['CNC JOB WORK', '410', 'Nos', '7.00', '2870.00', '998898', '18', 'RING 100 (JOB)'],
            ['CNC JOB WORK', '1531', 'Nos', '7.00', '10717.00', '998898', '18', 'RING 200 (JOB)'],
        ], ['CGST A/c' => '1222.83', 'SGST A/c' => '1222.83', 'Round Off' => '-0.66'], '16032.00'),
        xmlVoucher('AB/01', '2026-04-01', 'Kiran Tool Works', '24AAPFU0939F1Z1', 'Gujarat', [
            ['CNC JOB WORK', '210', 'Nos', '25.00', '5250.00', '998898', '18'],
        ], ['CGST A/c' => '472.50', 'SGST A/c' => '472.50'], '6195.00'),
        xmlVoucher('AB/03', '2026-04-07', 'Nova Infra', '27AAPFU0939F1ZV', 'Maharashtra', [
            ['25 MM COUPLER', '1739', 'Nos', '41.50', '72168.00', '7307', '18'],
        ], ['IGST A/c' => '12990.24', 'Round Off' => '-0.24'], '85158.00'),
    );
}

function sampleImport(string $bytes, string $mode = 'valid_only'): Import
{
    $path = 'imports/'.bin2hex(random_bytes(6)).'.xml';
    Storage::disk('local')->put($path, $bytes);
    $import = Import::query()->create([
        'user_id' => test()->user->id, 'type' => SalesXmlImporter::TYPE, 'file_path' => $path, 'mode' => $mode, 'status' => 'pending', 'summary' => [],
    ]);

    return app(SalesXmlImporter::class)->validate($import);
}

function allowNegativeStock(Company $company): void
{
    $company->update(['settings' => array_merge($company->settings ?? [], ['allow_negative_stock' => true])]);
}

it('reads UTF-16 exports with control characters', function () {
    $bills = TallyXmlReader::vouchers(sampleXml());
    expect($bills)->toHaveCount(3)
        ->and($bills[0])->toMatchArray(['number' => 'AB/02', 'date' => '2026-04-01', 'party' => 'Kiran Tool Works', 'file_total' => '16032.00', 'pincode' => '360004', 'address' => 'Plot 4, GIDC, Rajkot'])
        ->and($bills[0]['items'][0])->toMatchArray(['name' => 'CNC JOB WORK', 'qty' => '410', 'unit' => 'Nos', 'rate' => '7.00', 'gst_rate' => '18', 'hsn' => '998898', 'description' => 'RING 100 (JOB)']);

    // UTF-8 without BOM reads the same.
    $utf8 = mb_convert_encoding(substr(sampleXml(), 2), 'UTF-8', 'UTF-16LE');
    expect(TallyXmlReader::vouchers($utf8))->toHaveCount(3);
});

it('refuses files that are not a sales XML export', function () {
    expect(fn () => sampleImport('not xml at all'))->toThrow(DomainException::class, 'could not be read')
        ->and(fn () => sampleImport('<ENVELOPE><BODY/></ENVELOPE>'))->toThrow(DomainException::class, 'No bills were found');
});

it('previews new clients and products, then imports every bill with its own number and the file total', function () {
    allowNegativeStock($this->company);
    $import = sampleImport(sampleXml());
    $s = $import->summary;

    expect($s)->toMatchArray(['total' => 3, 'valid' => 3, 'invalid' => 0, 'existing' => 0])
        ->and($s['new_clients'])->toBe(['Kiran Tool Works', 'Nova Infra'])
        ->and($s['new_products'])->toBe(['CNC JOB WORK', '25 MM COUPLER'])
        ->and(collect($s['preview'])->pluck('total', 'number')->all())->toBe(['AB/02' => '16032.00', 'AB/01' => '6195.00', 'AB/03' => '85158.00']);

    app(SalesXmlImporter::class)->commit($import, $this->user);
    expect($import->fresh()->summary)->toMatchArray(['created' => 3, 'skipped' => 0]);

    $bills = Voucher::query()->with(['items', 'series'])->ofType(VoucherType::Sales)->orderBy('id')->get()->keyBy('voucher_number');
    expect($bills->keys()->all())->toBe(['AB/02', 'AB/01', 'AB/03'])
        ->and((string) $bills['AB/02']->grand_total)->toBe('16032.00')
        ->and((string) $bills['AB/02']->round_off)->toBe('-0.66')
        ->and((string) $bills['AB/02']->cgst_total)->toBe('1222.83')
        ->and((string) $bills['AB/03']->grand_total)->toBe('85158.00')
        ->and((string) $bills['AB/03']->igst_total)->toBe('12990.24')
        ->and($bills['AB/03']->is_interstate)->toBeTrue()
        ->and($bills['AB/02']->items->first()->description)->toBe('RING 100 (JOB)');

    // Numbers that do not fit the default series go in "Imported bills"; the default series is untouched.
    expect($bills->every(fn ($v) => $v->series->name === VoucherNumberService::IMPORTED_SERIES))->toBeTrue()
        ->and(VoucherSeries::query()->where('voucher_type', 'sales')->where('is_default', true)->value('next_number'))->toBe(1);

    $client = Ledger::query()->where('name', 'Nova Infra')->firstOrFail();
    expect($client->gstin)->toBe('27AAPFU0939F1ZV')->and($client->pincode)->toBe('360004')
        ->and(Product::query()->where('name', 'CNC JOB WORK')->value('type'))->toBe('service')
        ->and(Product::query()->where('name', '25 MM COUPLER')->value('type'))->toBe('goods');

    // Same file again: every bill is already in the books and nothing is changed.
    $again = sampleImport(sampleXml());
    expect($again->summary)->toMatchArray(['existing' => 3, 'valid' => 0]);
    app(SalesXmlImporter::class)->commit($again, $this->user);
    expect(Voucher::query()->count())->toBe(3)->and($again->fresh()->summary)->toMatchArray(['created' => 0, 'already_in_books' => 3]);
});

it('uses existing clients by name or GSTIN and refuses a supplier as the bill party', function () {
    allowNegativeStock($this->company);
    $byGstin = $this->party('Kiran Tools (Rajkot)');
    $byGstin->update(['gstin' => '24AAPFU0939F1Z1']);
    $this->party('Nova Infra', 'supplier', '27');

    $s = sampleImport(sampleXml())->summary;
    $rows = collect($s['preview'])->keyBy('number');
    expect($rows['AB/02']['party_status'])->toBe('gstin')
        ->and($rows['AB/02']['notes'])->toContain('matched by GSTIN')
        ->and($rows['AB/03']['ok'])->toBeFalse()
        ->and($rows['AB/03']['notes'])->toContain('is not a client here')
        ->and($s['new_clients'])->toBe([]);
});

it('stops bills that would take stock below zero when negative stock is off', function () {
    $s = sampleImport(sampleXml())->summary;
    $rows = collect($s['preview'])->keyBy('number');
    expect($rows['AB/02']['ok'])->toBeTrue() // services need no stock
        ->and($rows['AB/03']['ok'])->toBeFalse()
        ->and($rows['AB/03']['notes'])->toContain('Not enough stock of 25 MM COUPLER: the bill needs 1739, 0 in stock');

    $coupler = $this->product('25 MM COUPLER', '18', '2000', '30');
    $s = sampleImport(sampleXml())->summary;
    expect(collect($s['preview'])->firstWhere('number', 'AB/03')['ok'])->toBeTrue();
    expect($coupler->exists)->toBeTrue();
});

it('leaves out cancelled bills, other voucher types and repeated numbers', function () {
    allowNegativeStock($this->company);
    $item = [['CNC JOB WORK', '1', 'Nos', '100.00', '100.00', '998898', '18']];
    $tax = ['CGST A/c' => '9.00', 'SGST A/c' => '9.00'];
    $import = sampleImport(tallyEnvelope(
        xmlVoucher('X/1', '2026-04-02', 'Kiran Tool Works', null, 'Gujarat', $item, $tax, '118.00'),
        xmlVoucher('X/1', '2026-04-03', 'Kiran Tool Works', null, 'Gujarat', $item, $tax, '118.00'),
        xmlVoucher('X/2', '2026-04-03', 'Kiran Tool Works', null, 'Gujarat', $item, $tax, '118.00', cancelled: true),
        xmlVoucher('R/1', '2026-04-03', 'Kiran Tool Works', null, 'Gujarat', $item, $tax, '118.00', type: 'Receipt'),
        xmlVoucher('X/3', '2025-04-03', 'Kiran Tool Works', null, 'Gujarat', $item, $tax, '118.00'),
    ));
    $notes = collect($import->summary['preview'])->pluck('notes', 'row');

    expect($import->summary)->toMatchArray(['total' => 5, 'valid' => 1, 'invalid' => 4])
        ->and($notes[2])->toContain('Same bill number as bill 1')
        ->and($notes[3])->toContain('Cancelled')
        ->and($notes[4])->toContain('Not a sales bill (Receipt)')
        ->and($notes[5])->toContain('before the books beginning date');

    expect(fn () => app(SalesXmlImporter::class)->commit(sampleImport(tallyEnvelope(
        xmlVoucher('Y/1', '2026-04-02', 'Kiran Tool Works', null, 'Gujarat', $item, $tax, '118.00'),
        xmlVoucher('Y/1', '2026-04-02', 'Kiran Tool Works', null, 'Gujarat', $item, $tax, '118.00'),
    ), 'all_or_nothing'), $this->user))->toThrow(DomainException::class, 'nothing was imported');
    expect(Voucher::query()->count())->toBe(0);
});

it('puts a number that fits the default series in that series and moves the series past it', function () {
    allowNegativeStock($this->company);
    $series = VoucherSeries::query()->where('voucher_type', 'sales')->where('is_default', true)->firstOrFail();
    $number = $series->format(7);
    $item = [['CNC JOB WORK', '1', 'Nos', '100.00', '100.00', '998898', '18']];
    $import = sampleImport(tallyEnvelope(xmlVoucher($number, '2026-04-02', 'Kiran Tool Works', null, 'Gujarat', $item, ['CGST A/c' => '9.00', 'SGST A/c' => '9.00'], '118.00')));
    app(SalesXmlImporter::class)->commit($import, $this->user);

    $bill = Voucher::query()->firstOrFail();
    expect($bill->voucher_number)->toBe($number)->and($bill->series_id)->toBe($series->id)->and($bill->number_seq)->toBe(7)
        ->and($series->fresh()->next_number)->toBe(8);

    // The next bill typed in the app does not repeat it.
    $next = $this->voucher(VoucherType::Sales, ['date' => '2026-04-03', 'party_ledger_id' => $bill->party_ledger_id, 'items' => [
        ['product_id' => $bill->items->first()->product_id, 'qty' => '1', 'rate' => '50'],
    ]], $this->user);
    expect($next->voucher_number)->toBe($series->format(8));
});

it('imports our own sales XML export into another company (round trip)', function () {
    $customer = $this->party('Delhi Mart', 'customer', '07');
    $bowl = $this->product('Steel Bowl', '18', '50', '40');
    $bowl->update(['hsn_sac' => '732393']);
    $made = $this->voucher(VoucherType::Sales, ['date' => '2026-05-10', 'party_ledger_id' => $customer->id, 'items' => [
        ['product_id' => $bowl->id, 'qty' => '3', 'rate' => '100.50'],
    ]], $this->user);
    $file = app(TallySalesXml::class)->file($this->company, CarbonImmutable::parse('2026-04-01'), CarbonImmutable::parse('2027-03-31'), 'Sales');

    $other = $this->makeCompany($this->user, '24', ['name' => 'Second Co', 'gstin' => '24AAACA1234A1Z5', 'gst_registration_type' => 'regular']);
    allowNegativeStock($other);
    $import = sampleImport($file);
    expect($import->summary)->toMatchArray(['total' => 1, 'valid' => 1]);
    app(SalesXmlImporter::class)->commit($import, $this->user);

    $copy = Voucher::query()->where('company_id', $other->id)->firstOrFail();
    expect($copy->voucher_number)->toBe($made->voucher_number)
        ->and((string) $copy->grand_total)->toBe((string) $made->grand_total)
        ->and((string) $copy->igst_total)->toBe((string) $made->igst_total)
        ->and($copy->party->name)->toBe('Delhi Mart');
});

it('works through the API the app uses', function () {
    allowNegativeStock($this->company);
    app(CurrentCompany::class)->set(null);
    Sanctum::actingAs($this->user);
    $base = '/api/v1/companies/'.$this->company->id;

    $this->post($base.'/imports', ['type' => 'sales_xml', 'file' => UploadedFile::fake()->createWithContent('sales.pdf', 'x')], ['Accept' => 'application/json'])
        ->assertUnprocessable();

    $created = $this->post($base.'/imports', ['type' => 'sales_xml', 'file' => UploadedFile::fake()->createWithContent('SALES.XML', sampleXml())], ['Accept' => 'application/json'])
        ->assertCreated()->json('data');
    expect($created['summary'])->toMatchArray(['total' => 3, 'valid' => 3])
        ->and($created['summary']['preview'][0])->toHaveKeys(['number', 'date', 'party', 'party_status', 'file_total', 'total', 'status', 'notes']);

    $done = $this->postJson($base.'/imports/'.$created['id'].'/commit', ['mode' => 'valid_only'])->assertOk()->json('data');
    expect($done['status'])->toBe('committed')->and($done['summary']['created'])->toBe(3);
});

it('previews and imports on the web page, linked from the sales list', function () {
    allowNegativeStock($this->company);
    $import = sampleImport(sampleXml());
    $this->actingAs($this->user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);

    Livewire::test(ListSalesInvoices::class)->assertActionExists('importXml');

    Livewire::test(ImportSalesXml::class)->set('importId', $import->id)
        ->assertSee('3 bills · 3 ready')
        ->assertSee('2 new clients')
        ->assertSee('Import 3 bills')
        ->call('importNow')
        ->assertNotified()
        ->assertSee('Imported 3 bills.');
    expect(Voucher::query()->count())->toBe(3);
});

it('accepts a UTF-16 export uploaded on the web page, which is sniffed as plain text (Akash 24 Dec)', function () {
    $this->actingAs($this->user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);
    // A real UTF-16 export is sniffed as text/plain, so its stored copy gets a .txt name.
    $file = UploadedFile::fake()->createWithContent('SHIVSALES.xml', sampleXml())->mimeType('text/plain');
    expect($file->hashName())->toEndWith('.txt');

    Livewire::test(ImportSalesXml::class)->set('data.what', 'sales')
        ->set('data.file', [$file])
        ->call('check')
        ->assertSee('3 bills · 2 ready') // the goods bill has no stock here
        ->assertSee('Import 2 bills');
    expect(Import::query()->where('type', SalesXmlImporter::TYPE)->count())->toBe(1);
});

it('keeps a cash bill as a cash sale with the buyer name (Akash 24 Dec, bill SS/81)', function () {
    allowNegativeStock($this->company);
    $item = [['CNC JOB WORK', '50', 'NOS', '20.00', '1000.00', '998898', '18']];
    $cash = str_replace('<PARTYNAME>Cash</PARTYNAME>', '<PARTYNAME>Cash</PARTYNAME><PARTYMAILINGNAME>Ravi Kumar</PARTYMAILINGNAME>',
        xmlVoucher('C/81', '2026-10-01', 'Cash', null, 'Rajasthan', $item, ['IGST A/c' => '180.00'], '1180.00'));
    $import = sampleImport(tallyEnvelope($cash));
    $row = $import->summary['preview'][0];
    expect($row)->toMatchArray(['ok' => true, 'party_status' => 'cash'])->and($row['notes'])->toContain('Cash sale to Ravi Kumar')
        ->and($import->summary['new_clients'])->toBe([]);

    app(SalesXmlImporter::class)->commit($import, $this->user);
    $bill = Voucher::query()->firstOrFail();
    expect($bill->party_ledger_id)->toBeNull()
        ->and($bill->billing_name)->toBe('Ravi Kumar')
        ->and((string) $bill->igst_total)->toBe('180.00')
        ->and((string) $bill->grand_total)->toBe('1180.00')
        ->and(Ledger::query()->where('name', 'Ravi Kumar')->exists())->toBeFalse();
});

it('follows the GST in the file and matches names that differ only in spaces (Akash 24 Dec, bill SS/84)', function () {
    allowNegativeStock($this->company);
    // The client is in the books with double spaces and the wrong state; the file bills it in Gujarat with CGST + SGST.
    $client = $this->party('Kiran  Tool  Works', 'customer', '27');
    $item = [['CNC JOB WORK', '50', 'NOS', '560.00', '28000.00', '998898', '18']];
    $import = sampleImport(tallyEnvelope(
        xmlVoucher('B/84', '2026-10-05', 'Kiran Tool Works', null, 'Gujarat', $item, ['CGST A/c' => '2520.00', 'SGST A/C' => '2520.00'], '33040.00'),
    ));
    $row = $import->summary['preview'][0];
    expect($row['party_status'])->toBe('existing')->and($row['notes'])->toContain("Client's state here is Maharashtra");

    app(SalesXmlImporter::class)->commit($import, $this->user);
    $bill = Voucher::query()->firstOrFail();
    expect($bill->party_ledger_id)->toBe($client->id)
        ->and($bill->is_interstate)->toBeFalse()
        ->and((string) $bill->cgst_total)->toBe('2520.00')
        ->and((string) $bill->igst_total)->toBe('0.00')
        ->and(Ledger::query()->where('party_type', 'customer')->count())->toBe(1);
});

it('uses CGST and SGST when the file charged them, even if the place of supply names another state', function () {
    allowNegativeStock($this->company);
    $item = [['CNC JOB WORK', '1', 'NOS', '100.00', '100.00', '998898', '18']];
    $import = sampleImport(tallyEnvelope(
        xmlVoucher('B/86', '2026-10-05', 'Nova Infra', null, 'Maharashtra', $item, ['CGST A/c' => '9.00', 'SGST A/c' => '9.00'], '118.00'),
    ));
    app(SalesXmlImporter::class)->commit($import, $this->user);
    $bill = Voucher::query()->firstOrFail();
    expect($bill->is_interstate)->toBeFalse()->and((string) $bill->cgst_total)->toBe('9.00')->and((string) $bill->grand_total)->toBe('118.00');
});
