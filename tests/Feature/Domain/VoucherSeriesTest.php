<?php

declare(strict_types=1);

use App\Actions\Masters\VoucherSeriesActions;
use App\Domain\Exceptions\DomainException;
use App\Enums\VoucherType;
use App\Filament\App\Resources\VoucherSeries\Pages\ManageVoucherSeries;
use App\Filament\App\Resources\VoucherSeries\VoucherSeriesResource;
use App\Models\FinancialYear;
use App\Models\VoucherSeries;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/** Invoice & voucher numbering (modules 03, 20): same rules on the API and the web panel. */
beforeEach(function () {
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user);
    $this->fy = FinancialYear::query()->firstOrFail();
    $this->actions = app(VoucherSeriesActions::class);
});

it('creates a series and keeps one default per type and year', function () {
    $old = VoucherSeries::query()->where('voucher_type', 'sales')->where('is_default', true)->firstOrFail();

    $cash = $this->actions->create([
        'financial_year_id' => $this->fy->id, 'voucher_type' => 'sales', 'name' => 'Cash',
        'prefix' => 'CS/', 'next_number' => 7, 'padding' => 3, 'is_default' => true,
    ]);

    expect($cash->preview())->toBe('CS/007')
        ->and($cash->fresh()->is_default)->toBeTrue()
        ->and($old->fresh()->is_default)->toBeFalse()
        ->and(VoucherSeries::query()->where('voucher_type', 'purchase')->where('is_default', true)->count())->toBe(1);
});

it('rejects a second series with the same name for a type and year', function () {
    $this->actions->create(['financial_year_id' => $this->fy->id, 'voucher_type' => 'sales', 'name' => 'Cash']);
    $this->actions->create(['financial_year_id' => $this->fy->id, 'voucher_type' => 'sales', 'name' => 'Cash']);
})->throws(DomainException::class, 'already exists');

it('lets the next number move forward but never back past a used number', function () {
    $series = VoucherSeries::query()->where('voucher_type', 'sales')->where('is_default', true)->firstOrFail();
    $customer = $this->party('Ravi Stores');
    $product = $this->product('Bolt', '18', '10', '50');
    $line = ['product_id' => $product->id, 'qty' => '1', 'rate' => '100'];
    $this->voucher(VoucherType::Sales, ['date' => '2026-05-01', 'party_ledger_id' => $customer->id, 'items' => [$line]]);
    $this->voucher(VoucherType::Sales, ['date' => '2026-05-02', 'party_ledger_id' => $customer->id, 'items' => [$line]]);

    expect(fn () => $this->actions->update($series->fresh(), ['next_number' => 2]))
        ->toThrow(DomainException::class, 'higher than 2');

    $updated = $this->actions->update($series->fresh(), ['prefix' => 'GJ/', 'next_number' => 100, 'padding' => 5]);
    expect($updated->preview())->toBe('GJ/00100');
});

it('returns a 422 on the API for a duplicate series name', function () {
    Sanctum::actingAs($this->user);
    $base = '/api/v1/companies/'.$this->company->id.'/voucher-series';
    $body = ['financial_year_id' => $this->fy->id, 'voucher_type' => 'receipt', 'name' => 'Bank'];

    $this->postJson($base, $body)->assertCreated()->assertJsonPath('data.name', 'Bank');
    $this->postJson($base, $body)->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
});

it('builds the same preview as the model', function () {
    expect(VoucherSeriesResource::preview('INV/26-27/', 12, 4, '-A'))->toBe('INV/26-27/0012-A');
});

it('lists and creates series on the web numbering page', function () {
    $this->actingAs($this->user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);

    Livewire::test(ManageVoucherSeries::class)
        ->assertOk()
        ->assertCanSeeTableRecords(VoucherSeries::query()->where('financial_year_id', $this->fy->id)->get())
        ->callAction(CreateAction::class, [
            'financial_year_id' => $this->fy->id, 'voucher_type' => 'payment', 'name' => 'Petty cash',
            'prefix' => 'PC/', 'suffix' => '', 'next_number' => 1, 'padding' => 3, 'is_default' => false,
        ])
        ->assertHasNoActionErrors();

    expect(VoucherSeries::query()->where('name', 'Petty cash')->firstOrFail()->preview())->toBe('PC/001');
});
