<?php

declare(strict_types=1);

use App\Domain\Accounting\VoucherInput;
use App\Domain\Accounting\VoucherService;
use App\Domain\Exceptions\DomainException;
use App\Domain\Gst\Returns\Gstr1;
use App\Domain\Gst\Returns\Gstr3b;
use App\Domain\Gst\Returns\ReturnPeriod;
use App\Domain\Import\MeeshoImporter;
use App\Enums\VoucherType;
use App\Filament\App\Pages\ImportMeesho;
use App\Models\Import;
use App\Models\Ledger;
use App\Models\LedgerEntry;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Voucher;
use App\Support\Money;
use App\Support\Tenancy\CurrentCompany;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** Meesho sales less returns (T-260, Akash 25 Dec). The orders are made up; the headings are those of Meesho's GST report. */
const MEESHO_GSTIN = '24AAACA1234A1Z5';

beforeEach(function () {
    $this->travelTo('2026-12-10 11:00:00');
    Storage::fake('local');
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user, '24', ['gstin' => MEESHO_GSTIN, 'gst_registration_type' => 'regular']);
});

/**
 * An .xlsx as Meesho writes it. Row: [state, hsn, rate, qty, taxable, tax, extra columns by heading].
 *
 * @param  list<array{0: string, 1: int|string, 2: int|float|string, 3: int, 4: float, 5: float, 6?: array<string, mixed>}>  $rows
 */
function meeshoXlsx(array $rows, bool $returns = false, int $month = 11): string
{
    $head = ['identifier', 'sup_name', 'gstin', 'sub_order_num', 'order_date', ...($returns ? ['cancel_return_date'] : []), 'hsn_code', 'quantity', 'gst_rate',
        'total_taxable_sale_value', 'tax_amount', 'total_invoice_value', 'taxable_shipping', 'end_customer_state_new', 'enrollment_no', 'financial_year', 'month_number', 'supplier_id'];
    $out = [$head];
    foreach ($rows as $n => $r) {
        $line = ['identifier' => 'x', 'sup_name' => 'abc', 'gstin' => MEESHO_GSTIN, 'sub_order_num' => (string) (1000 + $n).'_1', 'order_date' => '2026-11-05', 'cancel_return_date' => '2026-11-20',
            'hsn_code' => $r[1], 'quantity' => $r[3], 'gst_rate' => $r[2], 'total_taxable_sale_value' => $r[4], 'tax_amount' => $r[5], 'total_invoice_value' => round($r[4] + $r[5], 2),
            'taxable_shipping' => 0, 'end_customer_state_new' => $r[0], 'enrollment_no' => '', 'financial_year' => 2026, 'month_number' => $month, 'supplier_id' => 77];
        $line = array_merge($line, $r[6] ?? []);
        $out[] = array_map(fn (string $h) => $line[$h], $head);
    }
    $book = new Spreadsheet;
    $book->getActiveSheet()->fromArray($out, null, 'A1', true);
    $file = tempnam(sys_get_temp_dir(), 'msh');
    (new Xlsx($book))->save($file);
    $bytes = (string) file_get_contents($file);
    unlink($file);

    return $bytes;
}

function meeshoImport(string $sales, ?string $returns = null, string $month = '2026-11', bool $stock = false): Import
{
    $path = 'imports/'.bin2hex(random_bytes(6)).'.xlsx';
    Storage::disk('local')->put($path, $sales);
    if ($returns !== null) {
        Storage::disk('local')->put(MeeshoImporter::returnsPath($path), $returns);
    }
    $importer = app(MeeshoImporter::class);

    return $importer->validate($importer->start($path, $month, $stock, test()->user, $returns !== null));
}

/** Gujarat (own state) two HSNs, Maharashtra two orders of one HSN, Kerala only a return. */
function meeshoMonth(): array
{
    return [
        meeshoXlsx([
            ['Gujarat', 6109, 5, 2, 400.00, 20.00],
            ['GUJARAT', 6109, 5, 1, 200.00, 10.00],
            ['Gujarat', 3926, 18, 1, 100.00, 18.00],
            ['Maharashtra', 6109, 5, 1, 333.33, 16.67],
            ['Maharashtra', 6109, 5, 1, 333.33, 16.67],
        ]),
        meeshoXlsx([
            ['Gujarat', 6109, 5, 1, 200.00, 10.00],
            ['Maharashtra', 6109, 5, 1, 333.33, 16.67],
            ['Kerala', 6109, 5, 1, 150.00, 7.50],
        ], returns: true),
    ];
}

it('merges the orders state-wise, takes the returns off and saves one bill per state', function () {
    $import = meeshoImport(...meeshoMonth());
    $s = $import->summary;
    expect($import->errors)->toBe([])
        ->and($s)->toMatchArray(['total' => 3, 'valid' => 3, 'existing' => 0, 'new_party' => true, 'new_products' => ['Product HSN 3926@18%', 'Product HSN 6109@5%']])
        ->and($s['totals'])->toMatchArray(['sales_qty' => '6', 'sales_taxable' => '1366.66', 'returns_qty' => '3', 'returns_taxable' => '683.33', 'net_taxable' => '683.33', 'net_cgst' => '19.00', 'net_sgst' => '19.00', 'net_igst' => '9.17', 'net_total' => '730.50', 'file_total' => '730.50'])
        ->and(Voucher::query()->count())->toBe(0);

    app(MeeshoImporter::class)->commit($import, $this->user);

    $party = Ledger::query()->where('name', 'Online Selling Through Meesho')->with('group')->sole();
    expect($party->group->system_key)->toBe('sundry_debtors');
    $all = Voucher::query()->with(['items.product', 'placeOfSupply'])->orderBy('id')->get();
    $by = $all->keyBy('placeOfSupply.name');
    expect($all)->toHaveCount(3)->and($all->pluck('party_ledger_id')->unique()->all())->toBe([$party->id])
        ->and($all->map(fn ($v) => $v->date->toDateString())->unique()->all())->toBe(['2026-11-30']);

    // Gujarat: 6109 = 600 - 200 = 400, 3926 = 100; CGST + SGST.
    expect($by['Gujarat'])->voucher_type->toBe(VoucherType::Sales)->taxable_total->toBe('500.00')->cgst_total->toBe('19.00')->sgst_total->toBe('19.00')->igst_total->toBe('0.00')->grand_total->toBe('538.00')
        ->and($by['Gujarat']->items->map(fn ($i) => [$i->product->name, $i->qty, $i->taxable_amount, $i->hsn_sac])->all())
        ->toBe([['Product HSN 3926@18%', '1.000', '100.00', '3926'], ['Product HSN 6109@5%', '2.000', '400.00', '6109']]);
    // Maharashtra: 666.66 - 333.33; the file's paise are kept through round-off.
    expect($by['Maharashtra'])->taxable_total->toBe('333.33')->igst_total->toBe('16.67')->cgst_total->toBe('0.00')->grand_total->toBe('350.00')->round_off->toBe('0.00');
    // Kerala had only a return: a credit note.
    expect($by['Kerala'])->voucher_type->toBe(VoucherType::CreditNote)->taxable_total->toBe('150.00')->igst_total->toBe('7.50');

    // Double entry, and Meesho owes exactly what the files come to.
    foreach ($all as $v) {
        expect((string) LedgerEntry::query()->where('voucher_id', $v->id)->sum('debit'))->toBe((string) LedgerEntry::query()->where('voucher_id', $v->id)->sum('credit'));
    }
    $entries = LedgerEntry::query()->where('ledger_id', $party->id)->get();
    expect(Money::str(Money::sum($entries->pluck('debit'))->minus(Money::sum($entries->pluck('credit')))))->toBe('730.50');
    // Own numbers, so the company's bill series is not used up, and no stock moves.
    expect($all->pluck('voucher_number')->all())->toBe(['MS/26-27/0001', 'MS/26-27/0002', 'MSR/26-27/0001'])
        ->and(StockMovement::query()->count())->toBe(0);
});

it('is B2C small in GSTR-1 even when a state is above one lakh or the party has a GSTIN', function () {
    $import = meeshoImport(meeshoXlsx([
        ['Maharashtra', 6109, 5, 500, 150000.00, 7500.00],
        ['Kerala', 6109, 5, 1, 100.00, 5.00],
    ]), meeshoXlsx([['Kerala', 6109, 5, 3, 300.00, 15.00]], returns: true));
    app(MeeshoImporter::class)->commit($import, $this->user);
    Ledger::query()->where('name', MeeshoImporter::PARTY)->sole()->update(['gstin' => '27AAPFU0939F1ZV']);

    $r = new Gstr1($this->company, ReturnPeriod::make('2026-11'));
    expect($r->table('b2cl'))->toBe([])->and($r->table('b2b'))->toBe([])->and($r->table('cdnur'))->toBe([])->and($r->table('cdnr'))->toBe([])
        ->and($r->table('b2cs'))->toBe([
            ['supply' => 'Inter-state', 'pos' => '27', 'rate' => '5.00', 'taxable' => '150000.00', 'cgst' => '0.00', 'sgst' => '0.00', 'igst' => '7500.00'],
            ['supply' => 'Inter-state', 'pos' => '32', 'rate' => '5.00', 'taxable' => '-200.00', 'cgst' => '0.00', 'sgst' => '0.00', 'igst' => '-10.00'],
        ])
        ->and($r->table('hsn_b2c')[0])->toMatchArray(['hsn' => '6109', 'qty' => '498.000', 'taxable' => '149800.00'])
        ->and($r->table('docs'))->toBe([]) // Meesho gives the invoice numbers, not we
        ->and(implode(' ', $r->notes()))->toContain('table 14')->toContain('1,49,800.00');
    expect(json_encode(new Gstr3b($this->company, ReturnPeriod::make('2026-11'))))->toBeString();

    // Editing the bill on the web keeps it a Meesho bill.
    $bill = Voucher::query()->ofType(VoucherType::Sales)->sole();
    app(VoucherService::class)->update($this->company, $bill, VoucherInput::fromArray(VoucherType::Sales, [
        'date' => '2026-11-30', 'party_ledger_id' => $bill->party_ledger_id, 'place_of_supply_state_id' => $bill->place_of_supply_state_id,
        'items' => [['product_id' => $bill->items->first()->product_id, 'qty' => '500', 'rate' => '300', 'gst_rate' => '5']],
    ]), $this->user);
    expect($bill->refresh())->sales_channel->toBe('meesho')->moves_stock->toBeFalse()->billing_gstin->toBeNull()
        ->and(StockMovement::query()->count())->toBe(0);
});

it('does not bring the same month in twice, and brings back a bill that was deleted', function () {
    [$sales, $returns] = meeshoMonth();
    $import = meeshoImport($sales, $returns);
    app(MeeshoImporter::class)->commit($import, $this->user);
    expect(fn () => app(MeeshoImporter::class)->commit($import, $this->user))->toThrow(DomainException::class, 'already committed');

    $again = meeshoImport($sales, $returns);
    expect($again->summary)->toMatchArray(['valid' => 0, 'existing' => 3, 'new_party' => false, 'new_products' => []]);
    app(MeeshoImporter::class)->commit($again, $this->user);
    expect(Voucher::query()->count())->toBe(3);

    app(VoucherService::class)->delete(Voucher::query()->where('voucher_number', 'MS/26-27/0002')->sole(), $this->user);
    $third = meeshoImport($sales, $returns);
    expect($third->summary)->toMatchArray(['valid' => 1, 'existing' => 2]);
    app(MeeshoImporter::class)->commit($third, $this->user);
    expect(Voucher::query()->count())->toBe(3)->and(Voucher::query()->where('voucher_number', 'MS/26-27/0003')->exists())->toBeTrue();
});

it('saves nothing when a row can not be used', function (array $row, string $message) {
    $import = meeshoImport(meeshoXlsx([['Gujarat', 6109, 5, 1, 100.00, 5.00], $row]));
    expect($import->summary['valid'])->toBe(0)->and($import->errors[0]['message'])->toContain($message)
        ->and(fn () => app(MeeshoImporter::class)->commit($import, $this->user))->toThrow(DomainException::class, 'Nothing was imported')
        ->and(Voucher::query()->count())->toBe(0)->and(Ledger::query()->where('name', MeeshoImporter::PARTY)->exists())->toBeFalse();
})->with([
    'unknown state' => [['Atlantis', 6109, 5, 1, 100.00, 5.00], 'row 3: state "Atlantis" is not known'],
    'rate not allowed' => [['Gujarat', 7117, 3, 1, 100.00, 3.00], 'row 3: GST 3% is not in your GST tax masters'],
    'not a number' => [['Gujarat', 6109, 5, 1, 100.00, 5.00, ['total_taxable_sale_value' => 'abc']], 'row 3'],
    'other month' => [['Gujarat', 6109, 5, 1, 100.00, 5.00, ['month_number' => 10]], '1 row is of October, but you chose November 2026'],
]);

it('refuses wrong, swapped and same files, another GSTIN and a month that is not over', function () {
    [$sales, $returns] = meeshoMonth();
    expect(fn () => meeshoImport($returns, $sales))->toThrow(DomainException::class, 'sales return file')
        ->and(fn () => meeshoImport($returns))->toThrow(DomainException::class, 'sales return file')
        ->and(fn () => meeshoImport($sales, $sales))->toThrow(DomainException::class, 'Both files are the same')
        ->and(fn () => meeshoImport('not an excel file'))->toThrow(DomainException::class, 'could not be read')
        ->and(fn () => meeshoImport($sales, $returns, '2026-12'))->toThrow(DomainException::class, 'is not over yet');

    $other = ['gstin' => '27AAPFU0939F1ZV'];
    expect(meeshoImport(meeshoXlsx([['Gujarat', 6109, 5, 1, 100.00, 5.00, $other]]))->errors[0]['message'])->toContain('GSTIN 27AAPFU0939F1ZV');
    // Two GSTINs in one file: only the rows of this company.
    $mixed = meeshoImport(meeshoXlsx([['Gujarat', 6109, 5, 1, 100.00, 5.00, $other], ['Gujarat', 6109, 5, 1, 40.00, 2.00]]));
    expect($mixed->errors)->toBe([])->and($mixed->summary['totals']['net_taxable'])->toBe('40.00')->and($mixed->summary['notes'][0])->toContain('Left out');
});

it('reads other spellings of states, percent rates and returns written as minus', function () {
    $import = meeshoImport(meeshoXlsx([
        ['Jammu & Kashmir', '6109', '5%', 2, 200.00, 10.00], ['ORISSA', 6109, 0.05, 1, 100.00, 5.00], ['Pondicherry', 6109, '5', 1, 100.00, 5.00],
        ['Dadra & Nagar Haveli', 6109, 5, 1, 100.00, 5.00], ['Andaman & Nicobar Islands', 6109, 5, 1, 100.00, 5.00], ['Andhra Pradesh', 6109, 5, 1, 100.00, 5.00],
    ]), meeshoXlsx([['Jammu and Kashmir', 6109, 5, -1, -100.00, -5.00]], returns: true));
    expect($import->errors)->toBe([])
        ->and(collect($import->summary['preview'])->pluck('taxable', 'state')->all())->toBe([
            '01-Jammu and Kashmir' => '100.00', '21-Odisha' => '100.00', '26-Dadra and Nagar Haveli and Daman and Diu' => '100.00',
            '34-Puducherry' => '100.00', '35-Andaman and Nicobar Islands' => '100.00', '37-Andhra Pradesh' => '100.00',
        ]);
});

it('reduces stock only when asked', function () {
    $this->product('Product HSN 6109@5%', '5', '10', '50');
    $import = meeshoImport(meeshoXlsx([['Gujarat', 6109, 5, 4, 400.00, 20.00]]), stock: true);
    expect($import->summary['new_products'])->toBe([]);
    app(MeeshoImporter::class)->commit($import, $this->user);
    expect((string) StockMovement::query()->where('direction', 'out')->sole()->qty)->toBe('4.000')
        ->and(Product::query()->where('name', 'like', 'Product HSN%')->count())->toBe(1);
});

it('keeps the paise of the single orders as round-off, so Meesho owes what the files say', function () {
    // GST of each order is 1.67; on the merged 66.66 it is 3.33.
    $import = meeshoImport(meeshoXlsx([['Kerala', 6109, 5, 1, 33.33, 1.67], ['Kerala', 6109, 5, 1, 33.33, 1.67]]));
    app(MeeshoImporter::class)->commit($import, $this->user);
    expect(Voucher::query()->sole())->taxable_total->toBe('66.66')->igst_total->toBe('3.33')->round_off->toBe('0.01')->grand_total->toBe('70.00');
});

it('works through the API and keeps other companies out', function () {
    [$sales, $returns] = meeshoMonth();
    Sanctum::actingAs($this->user);
    $url = '/api/v1/companies/'.$this->company->id.'/imports';
    $res = $this->post($url, [
        'type' => 'meesho', 'month' => '2026-11',
        'file' => UploadedFile::fake()->createWithContent('tcs_sales.xlsx', $sales), 'returns_file' => UploadedFile::fake()->createWithContent('tcs_sales_return.xlsx', $returns),
    ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.summary.valid', 3);
    $id = $res->json('data.id');
    expect($res->getContent())->not->toContain('imports/');

    Sanctum::actingAs($this->makeUser());
    $this->postJson("{$url}/{$id}/commit")->assertNotFound();
    Sanctum::actingAs($this->user);
    app(CurrentCompany::class)->set($this->company);
    $this->postJson("{$url}/{$id}/commit")->assertOk()->assertJsonPath('data.summary.created', 3);
    $this->postJson($url, ['type' => 'meesho'])->assertUnprocessable();
});

it('checks and saves the month on the web page', function () {
    [$sales, $returns] = meeshoMonth();
    $this->actingAs($this->user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);
    Livewire::test(ImportMeesho::class)->assertSet('data.month', '2026-11')
        ->set('data.file', [UploadedFile::fake()->createWithContent('tcs_sales.xlsx', $sales)])
        ->set('data.returns_file', [UploadedFile::fake()->createWithContent('tcs_sales_return.xlsx', $returns)])
        ->call('check')->assertHasNoErrors()->assertSee('November 2026: 3 bills ready')->assertSee('Product HSN 6109@5%')->assertSee('27-Maharashtra')
        ->call('importNow')->assertSee('Saved 3 bills.');
    expect(Voucher::query()->count())->toBe(3);
});
