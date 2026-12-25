<?php

declare(strict_types=1);

use App\Domain\Exceptions\DomainException;
use App\Domain\Gst\Returns\Gstr1;
use App\Domain\Gst\Returns\ReturnPeriod;
use App\Domain\Import\FlipkartImporter;
use App\Enums\VoucherType;
use App\Filament\App\Pages\ImportFlipkart;
use App\Filament\App\Pages\ImportMeesho;
use App\Models\AccountMember;
use App\Models\AccountRole;
use App\Models\Import;
use App\Models\User;
use App\Models\Voucher;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** Flipkart sales report (T-267, Akash 25 Dec). Headings and layout are those of a real report; the orders are made up. */
beforeEach(function () {
    $this->travelTo('2026-12-10 11:00:00');
    Storage::fake('local');
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user, '24', ['gstin' => '24AAACA1234A1Z5', 'gst_registration_type' => 'regular']);
});

/**
 * The report as Flipkart writes it: a help sheet, then all values as text.
 *
 * @param  list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string, 6?: array<string, string>}>  $rows  [event, sub event, state, qty, taxable, tax, other columns]
 * @param  list<array{0: string, 1: string}>  $cashBack  [invoice amount, taxable]
 */
function flipkartXlsx(array $rows, array $cashBack = []): string
{
    $head = ['Seller GSTIN', 'Order ID', 'Product Title/Description', 'HSN Code', 'Event Type', 'Event Sub Type', 'Order Date', 'Item Quantity', 'Price before discount',
        'Final Invoice Amount (Price after discount+Shipping Charges)', 'Type of tax', 'Taxable Value (Final Invoice Amount -Taxes)', 'CST Rate', 'CST Amount',
        'IGST Rate', 'IGST Amount', 'CGST Rate', 'CGST Amount', 'SGST Rate (or UTGST as applicable)', 'SGST Amount (Or UTGST as applicable)', 'TCS IGST Rate', 'TCS IGST Amount',
        'Buyer Invoice ID', 'Buyer Invoice Date', 'Buyer Invoice Amount', "Customer's Billing State", "Customer's Delivery State", 'Business GST Number', 'Beneficiary Name'];
    $out = [$head];
    foreach ($rows as [$event, $sub, $state, $qty, $taxable, $tax]) {
        $extra = $rows[count($out) - 1][6] ?? [];
        $local = $state === 'Gujarat';
        $half = (string) ((float) $tax / 2);
        $line = $extra + ['Seller GSTIN' => '24AAACA1234A1Z5', 'HSN Code' => '39241090', 'Event Type' => $event, 'Event Sub Type' => $sub, 'Order Date' => '2026-10-31 00:00:00', 'Item Quantity' => $qty,
            'Taxable Value (Final Invoice Amount -Taxes)' => $taxable, 'IGST Rate' => $local ? '0.0' : '18.0', 'IGST Amount' => $local ? '0.0' : $tax,
            'CGST Rate' => $local ? '9.0' : '0.0', 'CGST Amount' => $local ? $half : '0.0', 'SGST Rate (or UTGST as applicable)' => $local ? '9.0' : '0.0', 'SGST Amount (Or UTGST as applicable)' => $local ? $half : '0.0',
            'TCS IGST Rate' => '0.5', 'TCS IGST Amount' => '0.1', 'Buyer Invoice Date' => '2026-11-30 00:00:00.0', "Customer's Billing State" => 'Assam', "Customer's Delivery State" => $state, 'Business GST Number' => 'NA'];
        $out[] = array_map(fn (string $h): string => $line[$h] ?? 'x', $head);
    }
    $book = new Spreadsheet;
    $book->getActiveSheet()->setTitle('Help')->setCellValue('A1', 'Dear Seller,');
    $sheets = ['Sales Report' => $out, 'Cash Back Report' => [['Order ID', 'Document Type', 'Invoice Amount', 'Taxable Value', "Customer's Delivery State"], ...array_map(fn (array $c): array => ['OD1', 'Credit Note', $c[0], $c[1], 'Assam'], $cashBack)]];
    foreach ($sheets as $title => $lines) {
        $sheet = $book->createSheet()->setTitle($title);
        foreach ($lines as $r => $line) {
            foreach ($line as $c => $value) {
                $sheet->setCellValueExplicit([$c + 1, $r + 1], $value, DataType::TYPE_STRING);
            }
        }
    }
    $file = tempnam(sys_get_temp_dir(), 'fk');
    (new Xlsx($book))->save($file);
    $bytes = (string) file_get_contents($file);
    unlink($file);

    return $bytes;
}

function flipkartImport(string $bytes, string $month = '2026-11'): Import
{
    $path = 'imports/'.bin2hex(random_bytes(6)).'.xlsx';
    Storage::disk('local')->put($path, $bytes);
    $importer = app(FlipkartImporter::class);

    return $importer->validate($importer->start($path, $month, false, test()->user));
}

function flipkartMonth(): string
{
    return flipkartXlsx([
        ['Sale', 'Sale', 'Assam', '2.0', '400.00', '72.00'],
        ['Sale', 'Sale', 'Assam', '1.0', '200.00', '36.00'],
        ['Return', 'Return', 'Assam', '1.0', '-200.00', '-36.00'],
        ['Return', 'Cancellation', 'Assam', '1.0', '-100.00', '-18.00'],
        ['Return', 'Return Cancellation', 'Assam', '1.0', '100.00', '18.00'],
        ['Sale', 'Sale', 'Gujarat', '1.0', '100.00', '18.00'],
        ['Return', 'Return', 'Keralam', '1.0', '-50.00', '-9.00'],
    ], [['6.0', '5.08'], ['-1.0', '-0.85']]);
}

it('reduces returns by event type and saves one bill per state', function () {
    $import = flipkartImport(flipkartMonth());
    expect($import->errors)->toBe([])
        ->and($import->summary)->toMatchArray(['valid' => 3, 'party' => 'Online Selling Through Flipkart', 'new_products' => ['Product HSN 39241090@18%']])
        ->and($import->summary['totals'])->toMatchArray(['sales_qty' => '4', 'sales_taxable' => '700.00', 'returns_qty' => '2', 'returns_taxable' => '250.00', 'net_taxable' => '450.00', 'net_total' => '531.00', 'file_total' => '531.00'])
        ->and($import->summary['notes'])->toBe(['Cash Back Report: 4.23 taxable (5.00 with GST) of bank offers paid by Flipkart is not included.']);

    app(FlipkartImporter::class)->commit($import, $this->user);
    $by = Voucher::query()->with(['items.product', 'placeOfSupply', 'party'])->get()->keyBy('placeOfSupply.name');
    expect($by['Assam'])->voucher_number->toBe('FK/26-27/0001')->taxable_total->toBe('400.00')->igst_total->toBe('72.00')->grand_total->toBe('472.00')->sales_channel->toBe('flipkart')
        ->and($by['Assam']->party->name)->toBe('Online Selling Through Flipkart')
        ->and($by['Assam']->items->sole())->qty->toBe('2.000')->hsn_sac->toBe('39241090')
        ->and($by['Gujarat'])->cgst_total->toBe('9.00')->sgst_total->toBe('9.00')->igst_total->toBe('0.00')
        ->and($by['Kerala'])->voucher_type->toBe(VoucherType::CreditNote)->voucher_number->toBe('FKR/26-27/0001')->taxable_total->toBe('50.00');

    $r = new Gstr1($this->company, ReturnPeriod::make('2026-11'));
    expect(collect($r->table('b2cs'))->pluck('taxable', 'pos')->all())->toBe(['18' => '400.00', '24' => '100.00', '32' => '-50.00'])
        ->and($r->table('docs'))->toBe([])->and(implode(' ', $r->notes()))->toContain('Sales through Flipkart (450.00');

    expect(flipkartImport(flipkartMonth())->summary)->toMatchArray(['valid' => 0, 'existing' => 3]);
});

it('leaves out buyers with a GSTIN and stops on another month or an unknown event', function () {
    $sale = ['Sale', 'Sale', 'Assam', '1.0', '100.00', '18.00'];
    $b2b = flipkartImport(flipkartXlsx([$sale, [...$sale, ['Business GST Number' => '18AAPFU0939F1ZU']]]));
    expect($b2b->summary['totals']['net_taxable'])->toBe('100.00')->and($b2b->summary['notes'][0])->toContain('B2B')->toContain('118.00');

    expect(flipkartImport(flipkartXlsx([$sale]), '2026-10')->errors[0]['message'])->toContain('1 row is of November 2026, but you chose October 2026')
        ->and(flipkartImport(flipkartXlsx([['Sale', 'Gift', 'Assam', '1.0', '1.00', '0.18']]))->errors[0]['message'])->toContain('"Sale / Gift" is not known')
        ->and(flipkartImport(flipkartXlsx([[...$sale, ['Seller GSTIN' => '27AAPFU0939F1ZV']]]))->errors[0]['message'])->toContain('27AAPFU0939F1ZV');

    $book = new Spreadsheet;
    $file = tempnam(sys_get_temp_dir(), 'fk');
    (new Xlsx($book))->save($file);
    expect(fn () => flipkartImport((string) file_get_contents($file)))->toThrow(DomainException::class, 'not a Flipkart sales report');
    unlink($file);
});

it('works through the API and keeps other companies out', function () {
    Sanctum::actingAs($this->user);
    $url = '/api/v1/companies/'.$this->company->id.'/imports';
    $file = UploadedFile::fake()->createWithContent('flipkart.xlsx', flipkartMonth());
    $id = $this->post($url, ['type' => 'flipkart', 'month' => '2026-11', 'file' => $file], ['Accept' => 'application/json'])
        ->assertCreated()->assertJsonPath('data.summary.valid', 3)->json('data.id');
    Sanctum::actingAs($this->makeUser());
    $this->postJson("{$url}/{$id}/commit")->assertNotFound();
});

it('checks and saves the month on the web page', function () {
    $this->actingAs($this->user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);
    Livewire::test(ImportFlipkart::class)->set('data.file', [UploadedFile::fake()->createWithContent('flipkart.xlsx', flipkartMonth())])
        ->call('check')->assertHasNoErrors()->assertSee('November 2026: 3 bills ready')->assertSee('Online Selling Through Flipkart')
        ->call('importNow')->assertSee('Saved 3 bills.');
    expect(Voucher::query()->count())->toBe(3);
});

it('is closed to users whose role has no import right', function () {
    $role = AccountRole::query()->forceCreate(['account_id' => $this->user->account_id, 'name' => 'Viewer', 'permissions' => ['sales.view']]);
    $user = User::factory()->create(['account_id' => null]);
    AccountMember::query()->forceCreate(['account_id' => $this->user->account_id, 'user_id' => $user->id, 'account_role_id' => $role->id, 'name' => 'Viewer']);
    $this->actingAs($user);
    expect(ImportFlipkart::canAccess())->toBeFalse()->and(ImportMeesho::canAccess())->toBeFalse();
    $this->actingAs($this->user);
    expect(ImportFlipkart::canAccess())->toBeTrue();
});
