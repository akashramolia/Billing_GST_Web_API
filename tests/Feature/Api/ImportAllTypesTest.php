<?php

declare(strict_types=1);

use App\Domain\Import\MasterImporter;
use App\Models\Ledger;
use App\Models\Product;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Every Excel import (clients, suppliers, products, ledgers) end to end through the API the app uses,
 * which runs the same MasterImporter as the web page (Akash 22 Dec: "check every import and test that all").
 */
beforeEach(function () {
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user);
    app(CurrentCompany::class)->set(null);
    Sanctum::actingAs($this->user);
    $this->base = '/api/v1/companies/'.$this->company->id;
});

/** @param list<list<string|null>> $rows */
function xlsxUpload(string $type, array $rows): UploadedFile
{
    $sheet = new Spreadsheet;
    $sheet->getActiveSheet()->fromArray(array_merge([array_keys(MasterImporter::columns($type))], $rows), null, 'A1', true);
    $tmp = tempnam(sys_get_temp_dir(), 'imp');
    (new Xlsx($sheet))->save($tmp);

    return UploadedFile::fake()->createWithContent($type.'.xlsx', (string) file_get_contents($tmp));
}

function uploadImport(object $test, string $type, array $rows, array $extra = []): array
{
    return $test->post($test->base.'/imports', ['type' => $type, 'file' => xlsxUpload($type, $rows)] + $extra, ['Accept' => 'application/json'])
        ->assertCreated()->json('data');
}

/** Client list shaped like a real customer file: blank GSTINs, state only, other states, no city. */
function clientRows(): array
{
    $blank = fn (string $name, ?string $city, string $state, ?string $gstin) => [$name, null, $city, $state, null, $gstin, null, null, null, null, null, null, null];

    return [
        $blank('Angel Broking Desk', null, 'Gujarat', null),
        $blank('Balaji  Snacks  Pvt  Ltd', 'Rajkot', 'Gujarat', '24AAPFU0939F1Z1'),
        $blank('Delhi Traders', 'Delhi', 'Delhi', null),
        $blank('Mumbai Engineering Works', 'MUMBAI', 'Maharashtra', '27AAPFU0939F1ZV'),
        $blank('R.K. Engg Works', 'MUMBAI', 'Maharashtra', null),
        $blank('Zero Broking', 'Rajkot', 'Gujarat', null),
    ];
}

it('imports a real-looking client list in one go', function () {
    $import = uploadImport($this, 'clients', clientRows());
    expect($import['summary'])->toMatchArray(['total' => 6, 'valid' => 6, 'invalid' => 0, 'existing' => 0])
        ->and($import['errors'])->toBe([]);

    $this->postJson($this->base.'/imports/'.$import['id'].'/commit')->assertOk()
        ->assertJsonPath('data.status', 'committed')
        ->assertJsonPath('data.summary.created', 6);

    app(CurrentCompany::class)->set($this->company);
    expect(Ledger::query()->where('party_type', 'customer')->count())->toBe(6)
        ->and(Ledger::query()->where('name', 'Mumbai Engineering Works')->value('pan'))->toBe('AAPFU0939F');
});

it('imports suppliers, products and ledgers', function () {
    $suppliers = uploadImport($this, 'suppliers', [
        ['Rajkot Steel Mart', 'GIDC', 'Rajkot', 'Gujarat', '360003', '24AAPFU0939F1Z1', null, '9876543210', 'steel@example.com', '1500', 'Cr', '15', null],
    ]);
    $products = uploadImport($this, 'products', [
        ['32 mm Rebar Coupler', 'C32', 'COUPLER', 'Goods', 'NOS', '7307', '18', '25', '30', '10', '25', '5', 'Cold forged'],
        ['Fitting charges', null, null, 'Service', 'NOS', '998719', '18', null, '500', null, null, null, null],
    ]);
    $ledgers = uploadImport($this, 'ledgers', [
        ['HDFC Current A/c', 'Bank Accounts', '25000', 'Dr', null, null, null],
        ['Office Rent', 'Indirect Expenses', null, null, null, null, null],
    ]);

    foreach ([[$suppliers, 1], [$products, 2], [$ledgers, 2]] as [$imp, $n]) {
        expect($imp['errors'])->toBe([]);
        $this->postJson($this->base.'/imports/'.$imp['id'].'/commit')->assertOk()
            ->assertJsonPath('data.status', 'committed')
            ->assertJsonPath('data.summary.created', $n);
    }

    app(CurrentCompany::class)->set($this->company);
    expect(Ledger::query()->where('party_type', 'supplier')->where('name', 'Rajkot Steel Mart')->exists())->toBeTrue()
        ->and(Product::query()->where('name', 'Fitting charges')->value('type'))->toBe('service')
        ->and(Ledger::query()->where('name', 'HDFC Current A/c')->value('opening_balance'))->toBe('25000.00');
});

it('lets the app choose "update" when it presses Import after everything was skipped', function () {
    $first = uploadImport($this, 'clients', clientRows());
    $this->postJson($this->base.'/imports/'.$first['id'].'/commit')->assertOk();

    $again = uploadImport($this, 'clients', clientRows());
    expect($again['summary']['existing'])->toBe(6);

    $this->postJson($this->base.'/imports/'.$again['id'].'/commit')->assertOk()
        ->assertJsonPath('data.status', 'validated')
        ->assertJsonPath('data.summary.skipped', 6);

    $this->postJson($this->base.'/imports/'.$again['id'].'/commit', ['on_existing' => 'update'])->assertOk()
        ->assertJsonPath('data.status', 'committed')
        ->assertJsonPath('data.summary.updated', 6);
});

it('imports nothing in "all or nothing" mode when one row is bad, and the good rows with "valid rows only"', function () {
    $rows = [
        ['Good Co', null, 'Rajkot', 'Gujarat', null, null, null, null, null, null, null, null, null],
        ['Bad State Co', null, 'Rajkot', 'Atlantis', null, null, null, null, null, null, null, null, null],
    ];
    $import = uploadImport($this, 'clients', $rows, ['mode' => 'all_or_nothing']);
    $this->postJson($this->base.'/imports/'.$import['id'].'/commit')->assertStatus(422);

    $import = uploadImport($this, 'clients', $rows);
    $this->postJson($this->base.'/imports/'.$import['id'].'/commit')->assertOk()
        ->assertJsonPath('data.summary.created', 1)
        ->assertJsonPath('data.summary.skipped', 1)
        ->assertJsonPath('data.errors.0.column', 'state');
});
