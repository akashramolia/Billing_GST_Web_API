<?php

declare(strict_types=1);

use App\Domain\Gst\GstinValidator;
use App\Domain\Import\MasterImporter;
use App\Filament\App\Pages\ImportData;
use App\Models\Import;
use App\Models\Ledger;
use App\Models\Product;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** Excel import fixes from Akash's 21 Dec list: web "Import now" choices, GSTIN clean-up, state from GSTIN, deleted names. */
beforeEach(function () {
    Storage::fake('local');
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user);
});

/** @param list<list<string|int|float|null>> $rows */
function importFile(string $type, array $rows, string $mode = 'valid_only', string $onExisting = 'skip'): Import
{
    $sheet = new Spreadsheet;
    $sheet->getActiveSheet()->fromArray(array_merge([array_keys(MasterImporter::columns($type))], $rows), null, 'A1', true);
    $path = 'imports/'.bin2hex(random_bytes(6)).'.xlsx';
    Storage::disk('local')->makeDirectory('imports');
    (new Xlsx($sheet))->save(Storage::disk('local')->path($path));

    $import = Import::query()->create([
        'user_id' => auth()->id() ?? test()->user->id, 'type' => $type, 'file_path' => $path, 'mode' => $mode,
        'status' => 'pending', 'summary' => ['on_existing' => $onExisting],
    ]);

    return app(MasterImporter::class)->validate($import);
}

function productRow(string $name, string $purchase = '25', string $sales = '30'): array
{
    return [$name, '', 'COUPLER', 'Goods', 'NOS', '7307', '18', $purchase, $sales, '', '', '', ''];
}

it('uses the on-screen "If name already exists" choice when Import now is pressed after Check file', function () {
    $this->product('32 mm Rebar Coupler');
    $this->product('40 MM MBT Coupler');
    $import = importFile('products', [productRow('32 mm Rebar Coupler', '26', '31'), productRow('40 MM MBT Coupler', '27', '32')]);
    expect($import->summary['existing'])->toBe(2);

    $this->actingAs($this->user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);

    Livewire::test(ImportData::class)
        ->set('importId', $import->id)
        ->set('data.on_existing', 'update')
        ->call('importNow')
        ->assertNotified();

    expect($import->fresh()->summary)->toMatchArray(['created' => 0, 'updated' => 2, 'skipped' => 0, 'on_existing' => 'update'])
        ->and((string) Product::query()->where('name', '32 mm Rebar Coupler')->value('sales_rate'))->toBe('31.0000');
});

it('explains why nothing was imported when every name already exists, and lets Update it be tried at once', function () {
    $this->product('M-40 COLD FORGET COUPLER');
    $import = importFile('products', [productRow('M-40 COLD FORGET COUPLER', '25', '35')]);

    $this->actingAs($this->user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);

    $page = Livewire::test(ImportData::class)->set('importId', $import->id)->call('importNow')->assertNotified();
    expect($import->fresh()->status)->toBe('validated')
        ->and($import->fresh()->summary['skipped'])->toBe(1)
        ->and(ImportData::nothingImportedHint($import->fresh()))->toContain('Update it');

    $page->set('data.on_existing', 'update')->call('importNow');
    expect($import->fresh()->status)->toBe('committed')
        ->and($import->fresh()->summary['updated'])->toBe(1)
        ->and((string) Product::query()->where('name', 'M-40 COLD FORGET COUPLER')->value('sales_rate'))->toBe('35.0000');
});

it('offers "Import and update" right next to the preview when names already exist (Akash 22 Dec)', function () {
    $this->product('40 mm Cold Forged Coupler');
    $import = importFile('products', [productRow('40 mm Cold Forged Coupler', '25', '40'), productRow('New Coupler 50mm')]);

    $this->actingAs($this->user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);

    Livewire::test(ImportData::class)->set('importId', $import->id)
        ->assertSee('Import and update 1 existing')
        ->assertSee('Import 1 new only')
        ->assertDontSee('Import now')
        ->call('importNow', 'update')
        ->assertSee('Imported: 1 new, 1 updated, 0 skipped.');

    expect((string) Product::query()->where('name', '40 mm Cold Forged Coupler')->value('sales_rate'))->toBe('40.0000')
        ->and(Product::query()->where('name', 'New Coupler 50mm')->exists())->toBeTrue();
});

it('brings back a deleted product instead of failing with "already exists"', function () {
    $old = $this->product('Rolltech Paraller Coupler 16mm');
    $old->delete();

    $import = importFile('products', [productRow('Rolltech Paraller Coupler 16mm')]);
    expect($import->summary['valid'])->toBe(1);
    app(MasterImporter::class)->commit($import);

    expect($import->fresh()->summary['created'])->toBe(1)
        ->and(Product::query()->where('name', 'Rolltech Paraller Coupler 16mm')->count())->toBe(1)
        ->and(Product::withTrashed()->where('name', 'Rolltech Paraller Coupler 16mm')->count())->toBe(1);
});

it('accepts a GSTIN copied with spaces or non-breaking spaces and takes the state from it', function () {
    $nbsp = "\u{00A0}";
    $import = importFile('clients', [
        ['Shiv Steel', '', 'Rajkot', '', '', '24AAPFU0939F1Z1'.$nbsp, '', '', '', '', '', '', ''],
        ['Om Traders', '', 'Pune', '27-Maharashtra', '', ' 27AAPFU 0939F1ZV ', '', '', '', '', '', '', ''],
    ]);

    expect($import->errors)->toBe([])
        ->and($import->summary['valid'])->toBe(2);
    app(MasterImporter::class)->commit($import);

    $shiv = Ledger::query()->where('name', 'Shiv Steel')->firstOrFail();
    expect($shiv->gstin)->toBe('24AAPFU0939F1Z1')
        ->and($shiv->state_id)->toBe($this->state('24'))
        ->and($shiv->pan)->toBe('AAPFU0939F')
        ->and(Ledger::query()->where('name', 'Om Traders')->value('gstin'))->toBe('27AAPFU0939F1ZV');
});

it('still reports a GSTIN that does not match the state given', function () {
    $import = importFile('clients', [['Wrong State Co', '', '', 'Gujarat', '', '27AAPFU0939F1ZV', '', '', '', '', '', '', '']]);

    expect($import->errors[0]['column'])->toBe('gstin')
        ->and($import->errors[0]['message'])->toContain('27');
});

it('normalizes GSTINs with invisible characters everywhere', function () {
    expect(GstinValidator::normalize(" 24aapfu0939f1z1\u{200B}"))->toBe('24AAPFU0939F1Z1')
        ->and(GstinValidator::normalize("\u{00A0}"))->toBeNull();
});
