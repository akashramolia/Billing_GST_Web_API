<?php

declare(strict_types=1);

use App\Domain\Accounting\CompanyProvisioner;
use App\Filament\App\Pages\Reports;
use App\Filament\App\Resources\SalesInvoices\Pages\ListSalesInvoices;
use App\Filament\App\Resources\VoucherSeries\VoucherSeriesResource;
use App\Filament\App\Support\WorkingYear;
use App\Models\FinancialYear;
use App\Support\Tenancy\CurrentCompany;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Livewire\Livewire;

/** The web panel's financial year picker (the app's year picker). */
beforeEach(function () {
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user);
    $this->thisYear = FinancialYear::query()->firstOrFail();
    $this->nextYear = app(CompanyProvisioner::class)->createFinancialYear($this->company, CarbonImmutable::parse($this->thisYear->end_date)->addDay());
    app(CurrentCompany::class)->set($this->company);

    $this->actingAs($this->user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);
});

it('starts in the year that contains today and remembers the year picked', function () {
    $today = WorkingYear::current();
    expect(WorkingYear::id())->toBe($today?->id);

    $other = $today?->id === $this->thisYear->id ? $this->nextYear : $this->thisYear;
    WorkingYear::set($other);

    expect(WorkingYear::id())->toBe($other->id)
        ->and(VoucherSeriesResource::currentYearId())->toBe($other->id)
        ->and(array_keys(WorkingYear::options()))->toContain($this->thisYear->id, $this->nextYear->id);
});

it('ignores a year that belongs to another company', function () {
    WorkingYear::set($this->nextYear);
    $otherCompany = $this->makeCompany($this->makeUser(), attrs: ['name' => 'Other Co']);
    $foreignYear = FinancialYear::withoutGlobalScopes()->where('company_id', $otherCompany->id)->firstOrFail();

    app(CurrentCompany::class)->set($this->company);
    WorkingYear::set($foreignYear);

    expect(WorkingYear::id())->toBe($this->nextYear->id);
});

it('opens voucher lists and reports in the picked year', function () {
    WorkingYear::set($this->nextYear);

    Livewire::test(ListSalesInvoices::class)
        ->assertSet('tableFilters.financial_year_id.value', $this->nextYear->id);

    $reports = Livewire::test(Reports::class)->instance();
    expect($reports->filters()['financial_year_id'] ?? null)->toBe($this->nextYear->id);

    $reports->from = '2026-05-01';
    expect($reports->filters())->not->toHaveKey('financial_year_id');
});
