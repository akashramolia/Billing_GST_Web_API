<?php

declare(strict_types=1);

use App\Filament\App\Resources\SalesInvoices\Pages\CreateSalesInvoice;
use App\Models\Voucher;
use App\Support\Tenancy\CurrentCompany;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Livewire\Livewire;

/** T-214: on the web bill form the line Amount can be typed (e.g. rounded) and the rate is worked back from it. */
beforeEach(function () {
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user);
    $this->actingAs($this->user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);
    app(CurrentCompany::class)->set($this->company);
    $this->undoRepeaterFake = Repeater::fake();
});

afterEach(fn () => ($this->undoRepeaterFake)());

it('sets the rate from a typed amount and saves that amount', function () {
    $product = $this->product('Bolt', '18', '10', '20');
    $client = $this->party('Ravi Stores');

    Livewire::test(CreateSalesInvoice::class)
        ->fillForm(['party_ledger_id' => $client->id, 'items' => [['product_id' => $product->id, 'qty' => '3', 'rate' => '30', 'discount_pct' => '0', 'gst_rate' => '18']]])
        ->set('data.items.0.line_amount', '100')
        ->assertSet('data.items.0.rate', '33.3333')
        ->assertSet('data.items.0.line_amount', '100.00')
        ->call('create')
        ->assertHasNoFormErrors();

    $item = Voucher::query()->latest('id')->firstOrFail()->items()->firstOrFail();
    expect((string) $item->taxable_amount)->toBe('100.00')
        ->and((string) $item->rate)->toBe('33.3333')
        ->and((string) $item->cgst_amount)->toBe('9.00');
});

it('updates the amount when qty, rate or discount change', function () {
    $product = $this->product('Nut', '5');

    Livewire::test(CreateSalesInvoice::class)
        ->fillForm(['items' => [['product_id' => $product->id, 'qty' => '1', 'rate' => '100', 'discount_pct' => '0', 'gst_rate' => '5']]])
        ->set('data.items.0.qty', '4')
        ->assertSet('data.items.0.line_amount', '400.00')
        ->set('data.items.0.discount_pct', '10')
        ->assertSet('data.items.0.line_amount', '360.00')
        ->set('data.items.0.rate', '99.99')
        ->assertSet('data.items.0.line_amount', '359.96');
});

it('keeps the rate when the amount cannot set it', function () {
    $product = $this->product('Washer', '18');

    Livewire::test(CreateSalesInvoice::class)
        ->fillForm(['items' => [['product_id' => $product->id, 'qty' => '2', 'rate' => '50', 'discount_pct' => '100', 'gst_rate' => '18']]])
        ->set('data.items.0.line_amount', '500')
        ->assertSet('data.items.0.rate', '50')
        ->assertSet('data.items.0.line_amount', '0.00');
});
