<?php

declare(strict_types=1);

use App\Actions\Export\ExcelExportActions;
use App\Domain\Import\MasterImporter;
use App\Enums\VoucherType as T;
use App\Filament\App\Pages\ExportExcel;
use Filament\Facades\Filament;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;

/** Data Export Excel (T-280): one file, a sheet for each kind. */
beforeEach(function () {
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user);
    $this->cust = $this->party('Cust GJ');
    $this->party('Supplier', 'supplier');
    $this->widget = $this->product('Widget', '18', '10', '50');
    $this->sale = $this->voucher(T::Sales, ['date' => '2026-12-15', 'party_ledger_id' => $this->cust->id, 'items' => [['product_id' => $this->widget->id, 'qty' => '4', 'rate' => '100']]]);
});

function excelSheets(string $body): array
{
    $path = tempnam(sys_get_temp_dir(), 'x');
    file_put_contents($path, $body);
    $out = [];
    foreach (IOFactory::createReader('Xlsx')->load($path)->getAllSheets() as $sheet) {
        $out[$sheet->getTitle()] = $sheet->toArray();
    }
    unlink($path);

    return $out;
}

it('exports masters and entries of this company only', function () {
    $other = $this->makeCompany($this->makeUser());
    Sanctum::actingAs($this->user);
    $url = '/api/v1/companies/'.$this->company->id.'/exports/excel?from=2026-04-01&to=2027-03-31';
    $sheets = excelSheets($this->get($url)->assertOk()->streamedContent());
    expect(array_keys($sheets))->toBe(array_values(ExcelExportActions::SHEETS))
        ->and($sheets['Clients'][0])->toBe(array_keys(MasterImporter::columns('clients')))
        ->and(array_column($sheets['Clients'], 0))->toBe(['Firm Name', 'Cust GJ'])
        ->and(array_column($sheets['Suppliers'], 0))->toBe(['Firm Name', 'Supplier'])
        ->and($sheets['Products'])->toHaveCount(2)
        ->and($sheets['Entries'])->toHaveCount(2)
        ->and(array_slice($sheets['Entries'][1], 0, 4))->toBe(['15-12-2026', 'Sales', $this->sale->voucher_number, 'Cust GJ'])
        ->and((string) $sheets['Entries'][1][11])->toBe('472')
        ->and($sheets['Entry items'][1][4])->toBe('Widget');

    expect(array_keys(excelSheets($this->get($url.'&sheets[]=products')->assertOk()->streamedContent())))->toBe(['Products']);
    $this->getJson('/api/v1/companies/'.$this->company->id.'/exports/excel?sheets[]=entries')->assertUnprocessable();
    $this->getJson('/api/v1/companies/'.$other->id.'/exports/excel?sheets[]=products')->assertNotFound();
});

it('downloads from the web page', function () {
    $this->actingAs($this->user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);
    Livewire::test(ExportExcel::class)->assertOk()->call('download')->assertHasNoFormErrors()->assertFileDownloaded();
});
