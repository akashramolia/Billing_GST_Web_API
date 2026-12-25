<?php

declare(strict_types=1);

use App\Actions\Masters\LedgerActions;
use App\Domain\BankStatements\StatementPdf;
use App\Domain\Exceptions\DomainException;
use App\Domain\Purchases\BillParser;
use App\Domain\Purchases\PurchaseBillImporter;
use App\Enums\PartyType;
use App\Enums\VoucherType;
use App\Filament\App\Pages\PurchaseFromPdf;
use App\Models\Ledger;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Voucher;
use App\Pdf\InvoiceDesigns;
use App\Pdf\VoucherPdf;
use App\Support\Money;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/* Module 29 (T-247, Akash 25 Dec). The sample bills are made by tests/fixtures/purchase-bills/make.cjs. */

const BUYER_GSTIN = '24AAACC1206D1ZM';

function billPdf(string $name): string
{
    return (string) file_get_contents(base_path("tests/fixtures/purchase-bills/{$name}.pdf"));
}

/** @return array<string, mixed> */
function parseBill(string $content): array
{
    return app(BillParser::class)->parse(StatementPdf::open($content, []), BUYER_GSTIN, 'My Shop');
}

beforeEach(function () {
    Storage::fake('local');
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user, '24', ['name' => 'My Shop', 'gstin' => BUYER_GSTIN]);
    $this->importer = app(PurchaseBillImporter::class);
});

it('reads the head and lines of every sample layout', function (string $name, array $head, array $lines) {
    $b = parseBill(billPdf($name));
    expect([$b['supplier']['name'], $b['supplier']['gstin'], $b['bill_no'], $b['bill_date'], $b['printed']['total']])->toBe($head);
    expect(array_map(fn (array $i): array => [$i['name'], $i['hsn_sac'], $i['qty'], $i['unit'], $i['rate'], $i['discount_pct'], $i['gst_rate'], $i['amount']], $b['items']))->toBe($lines);
})->with([
    'memo' => ['memo', ['SHIV INDUSTRIES', '24ABCFS1234K1ZD', 'SI/73/26-27', '2026-08-23', '2048.00'], [['MEMORY CHESS', '9503', '30', null, '65', '0', '5', '1950.00']]],
    'boxed, two GST rates, freight as a line' => ['boxed', ['Laxmi Trading Co', '24AAACL4567M1Z8', 'LTC/118', '2026-09-05', '2644.00'], [
        ['Steel Pipe 20 mm', '7306', '12.5', 'Kgs', '82.4', '5', '18', '978.50'], ['Paper Bags', '48194000', '1000', 'Nos', '1.25', '0', '5', '1250.00'], ['Freight Charges', null, '1', null, '150', '0', '18', '150.00'],
    ]],
    'other state, discount in rupees, two copies' => ['online', ['Bright Home Products Pvt Ltd', '27AABCB5678K1Z9', 'BHP-2026-0412', '2026-08-14', '7041.36'], [
        ['Cotton printed double bed sheet with two pillow covers', '6304', '10', 'PCS', '440', '0', '5', '4400.00'], ['Water bottle 1 litre', '39233090', '24', 'PCS', '85.5', '0', '18', '2052.00'],
    ]],
    'figures centred beside wrapped names' => ['centred', ['Nova International', '24ABCFS1234K1ZD', 'NOVA2627195', '2026-07-04', '3843.00'], [
        ['F407 - MEMORY CHESS GAME', '9503', '30', 'Nos', '88', '0', '5', '2640.00'], ['F303A - GEOMETRIC SHAPE STACKER', '950300', '30', 'Nos', '34', '0', '5', '1020.00'],
    ]],
    'words drawn in pieces, charges below the table' => ['pieces', ['SHREE NOVA BRIGHT STEEL LTD', '24ABCFS1234K1ZD', 'N-3/2982', '2026-12-25', '16334.00'], [
        ['BRIGHT BAR - EN8D - HEX - 12.70 MM (0500)', '721550', '154', 'kgs', '88', '0', '18', '13552.00'], ['LOADING & UNLOADING', null, '1', null, '40', '0', '18', '40.00'], ['FORWORDING', null, '1', null, '250', '0', '18', '250.00'],
    ]],
    'rates with GST inside' => ['inclusive', ['Om Stationers', '24AAAPO1111A1ZT', '552', '2026-07-01', '2124.00'], [
        ['Register 200 page', null, '10', null, '100', '0', '18', '1000.00'], ['Ball pen box', null, '4', null, '200', '0', '18', '800.00'],
    ]],
]);

it('reads a bill that runs over two pages', function () {
    $b = parseBill(billPdf('two-pages'));
    expect($b['items'])->toHaveCount(70)->and((string) Money::sum(array_column($b['items'], 'amount')))->toBe('24850.00')->and($b['items'][69]['name'])->toBe('Toy 70');
});

it('reads the bills of our own invoice designs', function (string $design, string $supplierState) {
    $seller = $this->makeCompany($this->user, $supplierState, ['name' => 'Seller Traders', 'gstin' => $supplierState === '24' ? '24ABCFS1234K1ZD' : '27AABCB5678K1Z9', 'address' => '5 Ring Road']);
    $client = app(LedgerActions::class)->save(['name' => 'My Shop', 'gstin' => BUYER_GSTIN, 'state_id' => $this->state('24')], null, PartyType::Customer);
    $sale = $this->voucher(VoucherType::Sales, ['date' => '2026-12-12', 'party_ledger_id' => $client->id, 'items' => [
        ['product_id' => $this->product('Steel Bolt 10 mm', '18', '1000', '1')->id, 'qty' => '120', 'rate' => '12.35', 'discount_pct' => '2.5', 'hsn_sac' => '7318'],
        ['product_id' => $this->product('Cotton cloth', '5', '1000', '1')->id, 'qty' => '7.5', 'rate' => '210', 'hsn_sac' => '5208'],
    ]], $this->user);
    $b = parseBill((string) app(VoucherPdf::class)->render($seller, $sale, $design)->output());

    expect(strtoupper($b['supplier']['name']))->toBe('SELLER TRADERS')->and($b['supplier']['gstin'])->toBe($seller->gstin)
        ->and($b['bill_no'])->toBe($sale->voucher_number)->and($b['bill_date'])->toBe('2026-12-12')
        ->and($b['printed']['total'])->toBe((string) $sale->grand_total)
        ->and(array_map(fn (array $i): array => [$i['name'], $i['hsn_sac'], $i['qty'], $i['gst_rate'], $i['amount']], $b['items']))
        ->toBe([['Steel Bolt 10 mm', '7318', '120', '18', '1444.95'], ['Cotton cloth', '5208', '7.5', '5', '1575.00']]);
})->with(array_keys(InvoiceDesigns::ALL))->with(['24', '27']);

it('says so when the PDF is a scan or no bill', function () {
    expect(fn () => $this->importer->read($this->company, billPdf('scanned')))->toThrow(DomainException::class, 'scanned picture')
        ->and(fn () => $this->importer->read($this->company, 'not a pdf'))->toThrow(DomainException::class, 'could not be read')
        ->and(fn () => $this->importer->read($this->company, (string) file_get_contents(base_path('tests/fixtures/bank-statements/newest-first.pdf'))))->toThrow(DomainException::class)
        ->and(fn () => $this->importer->read($this->company, (string) file_get_contents(base_path('tests/fixtures/bank-statements/serial-and-centred.pdf'))))->toThrow(DomainException::class, 'password');
});

it('saves the bill with a new supplier and product, to the paisa', function () {
    $draft = $this->importer->read($this->company, billPdf('memo'));
    $check = $this->importer->check($this->company, $draft);
    expect($check['matches'])->toBeTrue()->and($check['problems'])->toBe([])->and($check['warnings'])->toBe([])->and(Voucher::query()->count())->toBe(0);

    $v = $this->importer->save($this->company, $draft, $this->user);
    expect($v->only(['reference_no', 'taxable_total', 'cgst_total', 'sgst_total', 'igst_total', 'round_off', 'grand_total']))
        ->toBe(['reference_no' => 'SI/73/26-27', 'taxable_total' => '1950.00', 'cgst_total' => '48.75', 'sgst_total' => '48.75', 'igst_total' => '0.00', 'round_off' => '0.50', 'grand_total' => '2048.00'])
        ->and($v->date->toDateString())->toBe('2026-08-23')
        ->and((string) $v->entries()->sum('debit'))->toBe((string) $v->entries()->sum('credit'));
    $supplier = Ledger::query()->findOrFail($v->party_ledger_id);
    expect($supplier->only(['name', 'gstin', 'pan', 'pincode', 'state_id']))->toBe(['name' => 'SHIV INDUSTRIES', 'gstin' => '24ABCFS1234K1ZD', 'pan' => 'ABCFS1234K', 'pincode' => '360022', 'state_id' => $this->state('24')])
        ->and($supplier->party_type)->toBe(PartyType::Supplier);
    $product = Product::query()->sole();
    expect([$product->name, $product->hsn_sac, $product->gst_rate, $product->purchase_rate, $product->unit->code])->toBe(['MEMORY CHESS', '9503', '5.00', '65.0000', 'PCS'])
        ->and((string) StockMovement::query()->where('product_id', $product->id)->sum('qty'))->toBe('30.000');

    // The same draft again (double click) changes nothing.
    expect($this->importer->save($this->company, $draft, $this->user)->id)->toBe($v->id)->and(Voucher::query()->count())->toBe(1);
    // The same PDF again is stopped.
    $again = $this->importer->read($this->company, billPdf('memo'));
    expect($this->importer->check($this->company, $again)['warnings'][0])->toContain('already in your books')
        ->and(fn () => $this->importer->save($this->company, $again, $this->user))->toThrow(DomainException::class, 'already entered');
});

it('uses IGST for a supplier of another state and agrees with every sample total', function (string $name, string $total, string $igst) {
    $draft = $this->importer->read($this->company, billPdf($name));
    expect($this->importer->check($this->company, $draft))->toMatchArray(['matches' => true, 'warnings' => []]);
    $v = $this->importer->save($this->company, $draft, $this->user);
    expect((string) $v->grand_total)->toBe($total)->and((string) $v->igst_total)->toBe($igst);
})->with([['online', '7041.36', '589.36'], ['boxed', '2644.00', '0.00'], ['inclusive', '2124.00', '0.00'], ['centred', '3843.00', '0.00'], ['pieces', '16334.00', '0.00'], ['two-pages', '27832.00', '0.00']]);

it('remembers which product the supplier\'s name means', function () {
    $mine = $this->product('Chess board small', '5');
    $draft = $this->importer->read($this->company, billPdf('memo'));
    $draft['items'][0]['name'] = 'Chess board small';
    $v = $this->importer->save($this->company, $draft, $this->user);
    expect($v->items->sole()->product_id)->toBe($mine->id)->and($v->items->sole()->description)->toBe('MEMORY CHESS')->and(Product::query()->count())->toBe(1);
    expect($this->importer->read($this->company, billPdf('memo'))['items'][0]['name'])->toBe('Chess board small');
});

it('finds the supplier by GSTIN and warns about anything that does not agree', function () {
    $saved = app(LedgerActions::class)->save(['name' => 'Shiv Toys Rajkot', 'gstin' => '24ABCFS1234K1ZD', 'state_id' => $this->state('24')], null, PartyType::Supplier);
    $draft = $this->importer->read($this->company, billPdf('memo'));
    expect($draft['supplier']['name'])->toBe('Shiv Toys Rajkot')->and($this->importer->check($this->company, $draft)['supplier_id'])->toBe($saved->id);

    $draft['items'][0]['qty'] = '31';
    $draft['buyer_gstins'] = ['27AABCB5678K1Z9'];
    $check = $this->importer->check($this->company, $draft);
    expect($check['matches'])->toBeFalse()->and($check['warnings'])->toHaveCount(2)->and($check['problems'])->toBe([]);
    $draft['items'][0] = ['qty' => 'abc', 'gst_rate' => '33'] + $draft['items'][0];
    $draft['bill_no'] = '';
    expect($this->importer->check($this->company, $draft)['problems'])->toHaveCount(3)
        ->and(fn () => $this->importer->save($this->company, $draft, $this->user))->toThrow(DomainException::class);
});

it('keeps a customer of the same name apart and saves nothing when a line fails', function () {
    $this->party('SHIV INDUSTRIES');
    $draft = $this->importer->read($this->company, billPdf('memo'));
    expect($draft['supplier']['name'])->toBe('SHIV INDUSTRIES (Supplier)');
    $draft['date'] = '2020-01-01';
    expect(fn () => $this->importer->save($this->company, $draft, $this->user))->toThrow(DomainException::class)
        ->and(Ledger::query()->where('name', 'SHIV INDUSTRIES (Supplier)')->exists())->toBeFalse()->and(Product::query()->count())->toBe(0);
});

it('works on the web page: read, correct, save, open', function () {
    $this->actingAs($this->user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);
    $page = Livewire::test(PurchaseFromPdf::class)
        ->set('data.file', [UploadedFile::fake()->createWithContent('bill.pdf', billPdf('memo'))])
        ->call('readPdf')->assertHasNoErrors()
        ->assertSee('Same as the PDF')->assertSee('New supplier')->assertSet('bill.bill_no', 'SI/73/26-27');
    expect(Storage::disk('local')->allFiles('tmp-uploads'))->toBe([]);
    $page->set('bill.items.0.qty', '31')->assertSee('The PDF says ₹ 2,048.00')
        ->set('bill.items.0.qty', '30')->assertSee('Same as the PDF')
        ->call('saveBill')->assertHasNoErrors()->assertSee('Open purchase');
    expect((string) Voucher::query()->sole()->grand_total)->toBe('2048.00');
});

it('reads, checks and saves through the API, only in the user\'s own company', function () {
    Sanctum::actingAs($this->user);
    $base = '/api/v1/companies/'.$this->company->id.'/purchases/from-pdf';
    $file = fn () => UploadedFile::fake()->createWithContent('bill.pdf', billPdf('memo'));
    $r = $this->post($base, ['file' => $file()], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.bill_no', 'SI/73/26-27')->assertJsonPath('meta.check.matches', true);
    $draft = $r->json('data');
    $this->postJson($base.'/check', ['bill_no' => ''] + $draft)->assertOk()->assertJsonPath('meta.check.problems.0', 'Type the supplier bill no.');
    $this->postJson($base.'/save', $draft)->assertCreated()->assertJsonPath('data.grand_total', '2048.00');
    $this->postJson($base.'/save', $draft)->assertOk();
    $this->post($base, ['file' => UploadedFile::fake()->createWithContent('x.pdf', billPdf('scanned'))], ['Accept' => 'application/json'])->assertStatus(422);

    Sanctum::actingAs($this->makeUser());
    $this->post($base, ['file' => $file()], ['Accept' => 'application/json'])->assertNotFound();
    $this->postJson($base.'/check', $draft)->assertNotFound();
    $this->postJson($base.'/save', $draft)->assertNotFound();
});
