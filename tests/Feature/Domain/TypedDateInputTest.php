<?php

declare(strict_types=1);

use App\Filament\App\Pages\SalesPurchaseReports;
use App\Filament\App\Resources\Receipts\Pages\CreateReceipt;
use App\Filament\App\Resources\SalesInvoices\Pages\CreateSalesInvoice;
use App\Filament\App\Resources\SalesInvoices\Pages\ListSalesInvoices;
use App\Filament\App\Support\DateInput;
use Filament\Facades\Filament;
use Livewire\Livewire;

/** Date fields on the web can be typed (DD-MM-YYYY) as well as picked (T-148). */
beforeEach(function () {
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user, '24', ['gstin' => '24AAACA1234A1Z5', 'gst_registration_type' => 'regular']);
    $this->actingAs($this->user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);
});

it('shows a box to type the date in, with the calendar button, on bills and receipts', function (string $page) {
    Livewire::test($page)
        ->assertOk()
        ->assertSeeHtml('aristoDateInput')
        ->assertSeeHtml('placeholder="DD-MM-YYYY"')
        ->assertSeeHtml('Pick from calendar')
        ->assertSet('data.date', now()->toDateString());
})->with([
    'sales invoice' => [CreateSalesInvoice::class],
    'receipt' => [CreateReceipt::class],
]);

it('takes a typed date in the export dialog', function () {
    Livewire::test(ListSalesInvoices::class)
        ->callAction('exportTally', ['from' => '01-08-2026', 'to' => '31/08/2026', 'voucher_type' => 'Sales'])
        ->assertHasNoActionErrors()
        ->assertNotified();
});

it('refuses a date that does not exist, with a message that says how to type it', function () {
    Livewire::test(ListSalesInvoices::class)
        ->callAction('exportTally', ['from' => '31-02-2026', 'to' => '31-08-2026', 'voucher_type' => 'Sales'])
        ->assertHasActionErrors(['from' => DateInput::INVALID_MESSAGE]);
});

it('refuses a wrong typed date on a new sales invoice instead of saving the old one', function () {
    Livewire::test(CreateSalesInvoice::class)
        ->fillForm(['date' => '31-04-2026'])
        ->call('create')
        ->assertHasFormErrors(['date' => DateInput::INVALID_MESSAGE]);
});

it('runs reports from typed dates and ignores a half-typed one', function () {
    $page = Livewire::test(SalesPurchaseReports::class)->instance();

    $page->from = '2026-04-01';
    $page->to = '22-12-2026';
    expect($page->filters())->toMatchArray(['from' => '2026-04-01', 'to' => '2026-12-22'])
        ->not->toHaveKey('financial_year_id');

    $page->from = '05-01-20';
    $page->to = '31-13-2026';
    expect($page->filters())->not->toHaveKey('to')
        ->and($page->filters()['from'])->toBe('2020-01-05');

    $page->from = '5-1-202';
    expect($page->filters())->not->toHaveKey('from')->not->toHaveKey('to');
});
