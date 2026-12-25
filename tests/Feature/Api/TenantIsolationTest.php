<?php

declare(strict_types=1);

use App\Enums\VoucherType;
use App\Support\Tenancy\CurrentCompany;
use Laravel\Sanctum\Sanctum;

/** SECURITY §1 / T-117: another account's company and records are invisible (404), never 403. */
beforeEach(function () {
    $this->owner = $this->makeUser();
    $this->company = $this->makeCompany($this->owner);
    $this->client = $this->party('Victim Client');
    $this->product = $this->product('Victim Product', '18', '10', '5');
    $this->invoice = $this->voucher(VoucherType::Sales, [
        'date' => '2026-12-12', 'party_ledger_id' => $this->client->id,
        'items' => [['product_id' => $this->product->id, 'qty' => '1', 'rate' => '100']],
    ], $this->owner);

    $this->intruder = $this->makeUser();
    $this->intruderCompany = $this->makeCompany($this->intruder);
    app(CurrentCompany::class)->set(null);
    Sanctum::actingAs($this->intruder);
});

it('returns 404 for every route of a company the user does not own', function (string $method, string $path) {
    $base = '/api/v1/companies/'.$this->company->id;
    $path = strtr($path, ['{ledger}' => $this->client->id, '{product}' => $this->product->id, '{voucher}' => $this->invoice->id]);
    $this->json($method, $base.$path, ['reason' => 'x'])->assertNotFound()->assertJsonPath('code', 'COMPANY_NOT_FOUND');
})->with([
    ['GET', ''], ['PUT', ''], ['DELETE', ''], ['GET', '/settings'], ['GET', '/dashboard'], ['GET', '/logo'],
    ['GET', '/financial-years'], ['GET', '/voucher-series'], ['GET', '/groups'], ['GET', '/ledgers'],
    ['GET', '/ledgers/{ledger}'], ['GET', '/ledgers/{ledger}/statement'], ['GET', '/clients'], ['GET', '/clients/{ledger}'],
    ['GET', '/clients/{ledger}/outstanding'], ['GET', '/products'], ['GET', '/products/{product}'], ['GET', '/stock'],
    ['GET', '/sales-invoices'], ['GET', '/sales-invoices/{voucher}'], ['GET', '/sales-invoices/{voucher}/pdf'],
    ['POST', '/sales-invoices/{voucher}/cancel'], ['POST', '/sales-invoices/{voucher}/share-link'], ['GET', '/vouchers/{voucher}/history'],
    ['GET', '/clients/{ledger}/audit'], ['GET', '/ledgers/{ledger}/audit'], ['GET', '/products/{product}/audit'],
    ['GET', '/reports/trial-balance'], ['GET', '/reports/sales-register'], ['POST', '/imports'], ['GET', '/exports/tally-sales'], ['GET', '/exports/books-xml'],
]);

it('returns 404 for another company\'s record through the user\'s own company', function () {
    $own = '/api/v1/companies/'.$this->intruderCompany->id;
    $this->getJson($own.'/ledgers/'.$this->client->id)->assertNotFound();
    $this->getJson($own.'/products/'.$this->product->id)->assertNotFound();
    $this->getJson($own.'/sales-invoices/'.$this->invoice->id)->assertNotFound();
    $this->getJson($own.'/vouchers/'.$this->invoice->id)->assertNotFound();
});

it('rejects another company\'s ids inside a request body', function () {
    $this->postJson('/api/v1/companies/'.$this->intruderCompany->id.'/sales-invoices', [
        'date' => '2026-12-12', 'party_ledger_id' => $this->client->id,
        'items' => [['product_id' => $this->product->id, 'qty' => '1', 'rate' => '100']],
    ])->assertStatus(422);
});

it('only lists the user\'s own companies', function () {
    $ids = collect($this->getJson('/api/v1/companies')->assertOk()->json('data'))->pluck('id');
    expect($ids->all())->toBe([$this->intruderCompany->id]);
});
