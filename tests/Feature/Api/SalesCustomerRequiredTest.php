<?php

declare(strict_types=1);

use App\Domain\Accounting\VoucherInput;
use App\Enums\VoucherType;
use App\Filament\App\Resources\SalesInvoices\Pages\CreateSalesInvoice;
use App\Filament\App\Resources\SalesInvoices\Pages\EditSalesInvoice;
use App\Support\Tenancy\CurrentCompany;
use Filament\Facades\Filament;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/** Every sales bill needs a customer, on web and app (Akash 22 Dec). Old bills saved without one still open. */
beforeEach(function () {
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user);
    $this->client = $this->party('Ravi Stores');
    $this->bolt = $this->product('Bolt', '18', '50', '10');
    $this->line = ['product_id' => $this->bolt->id, 'qty' => '2', 'rate' => '100'];
    // A bill saved before this rule, with no customer (the old "cash sale").
    $this->oldCashBill = $this->voucher(VoucherType::Sales, ['date' => '2026-05-01', 'billing_name' => 'Walk-in', 'items' => [$this->line]]);
    $this->base = '/api/v1/companies/'.$this->company->id;
});

it('refuses to save a sales bill from the app without a customer, with a clear message', function () {
    app(CurrentCompany::class)->set(null);
    Sanctum::actingAs($this->user);

    $this->postJson($this->base.'/sales-invoices', ['date' => '2026-05-02', 'items' => [$this->line]])
        ->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonPath('errors.party_ledger_id.0', VoucherInput::CUSTOMER_REQUIRED);

    // Totals still work while the bill is being filled in.
    $this->postJson($this->base.'/sales-invoices/calculate', ['date' => '2026-05-02', 'items' => [$this->line]])->assertOk();

    $this->postJson($this->base.'/sales-invoices', ['date' => '2026-05-02', 'party_ledger_id' => $this->client->id, 'items' => [$this->line]])
        ->assertCreated();
});

it('still opens an old bill without a customer, but asks for one before an edit is saved', function () {
    app(CurrentCompany::class)->set(null);
    Sanctum::actingAs($this->user);
    $url = $this->base.'/sales-invoices/'.$this->oldCashBill->id;

    $this->getJson($url)->assertOk()->assertJsonPath('data.party_ledger_id', null);

    $this->putJson($url, ['date' => '2026-05-01', 'items' => [$this->line]])
        ->assertStatus(422)
        ->assertJsonPath('errors.party_ledger_id.0', VoucherInput::CUSTOMER_REQUIRED);

    $this->putJson($url, ['date' => '2026-05-01', 'party_ledger_id' => $this->client->id, 'items' => [$this->line]])
        ->assertOk()
        ->assertJsonPath('data.party_ledger_id', $this->client->id);
});

it('makes Customer required on the web sales bill and drops the cash customer fields', function () {
    $this->actingAs($this->user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);

    Livewire::test(CreateSalesInvoice::class)
        ->assertFormFieldExists('party_ledger_id', fn ($field) => $field->isRequired())
        ->assertFormFieldDoesNotExist('billing_name')
        ->assertFormFieldDoesNotExist('billing_mobile')
        ->fillForm(['date' => '2026-05-02', 'party_ledger_id' => null, 'items' => [$this->line]])
        ->call('create')
        ->assertHasFormErrors(['party_ledger_id' => 'required']);

    Livewire::test(EditSalesInvoice::class, ['record' => $this->oldCashBill->getRouteKey()])
        ->assertOk()
        ->assertFormSet(['party_ledger_id' => null])
        ->call('save')
        ->assertHasFormErrors(['party_ledger_id' => 'required']);
});
