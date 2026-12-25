<?php

declare(strict_types=1);

use App\Models\SharedLink;
use App\Models\Voucher;
use App\Pdf\InvoiceDesigns;
use App\Pdf\VoucherPdf;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Spatie\Activitylog\Models\Activity;

/** End-to-end API flow (T-110..T-120): the same path the Flutter app takes. */
beforeEach(function () {
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user);
    $this->client = $this->party('Mumbai Traders', 'customer', '27');
    $this->supplier = $this->party('Rajkot Steel', 'supplier');
    $this->bolt = $this->product('Bolt', '18', '200', '7');
    app(CurrentCompany::class)->set(null);
    Sanctum::actingAs($this->user);
    $this->base = '/api/v1/companies/'.$this->company->id;
});

it('registers, verifies gate and logs in', function () {
    $this->postJson('/api/v1/auth/register', [
        'name' => 'New', 'business_name' => 'New Biz', 'email' => 'new@example.com', 'mobile' => '9876543210',
        'password' => 'Secret#123', 'password_confirmation' => 'Secret#123', 'device_name' => 'test',
    ])->assertCreated()->assertJsonPath('data.user.email_verified', false)->assertJsonStructure(['data' => ['token']]);

    $this->postJson('/api/v1/auth/login', ['email' => 'new@example.com', 'password' => 'wrong', 'device_name' => 't'])
        ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
});

it('creates an inter-state sales invoice with IGST and is idempotent on client_uuid', function () {
    $payload = [
        'client_uuid' => '1b4e28ba-2fa1-11d2-883f-0016d3cca427',
        'date' => '2026-12-12',
        'party_ledger_id' => $this->client->id,
        'items' => [['product_id' => $this->bolt->id, 'qty' => '120', 'rate' => '12', 'discount_pct' => '5']],
    ];

    $first = $this->postJson($this->base.'/sales-invoices', $payload)->assertCreated()
        ->assertJsonPath('data.voucher_number', 'INV/26-27/0001')
        ->assertJsonPath('data.taxable_total', '1368.00')
        ->assertJsonPath('data.igst_total', '246.24')
        ->assertJsonPath('data.cgst_total', '0.00')
        ->assertJsonPath('data.round_off', '-0.24')
        ->assertJsonPath('data.grand_total', '1614.00');

    $this->postJson($this->base.'/sales-invoices', $payload)->assertOk()
        ->assertJsonPath('data.id', $first->json('data.id'));
});

it('blocks a sale beyond stock and rejects an unbalanced journal', function () {
    $this->postJson($this->base.'/sales-invoices', [
        'date' => '2026-12-12', 'party_ledger_id' => $this->client->id,
        'items' => [['product_id' => $this->bolt->id, 'qty' => '201', 'rate' => '12']],
    ])->assertStatus(422)->assertJsonPath('code', 'INSUFFICIENT_STOCK');

    $cash = $this->getJson($this->base.'/ledgers?group_key=cash_in_hand')->json('data.0.id');
    $this->postJson($this->base.'/journals', [
        'date' => '2026-12-12',
        'items' => [['ledger_id' => $cash, 'dr_cr' => 'dr', 'amount' => '100'], ['ledger_id' => $this->client->id, 'dr_cr' => 'cr', 'amount' => '90']],
    ])->assertStatus(422)->assertJsonPath('code', 'UNBALANCED_VOUCHER');
});

it('allocates a receipt against a bill and keeps the trial balance equal', function () {
    $inv = $this->postJson($this->base.'/sales-invoices', [
        'date' => '2026-12-12', 'party_ledger_id' => $this->client->id,
        'items' => [['product_id' => $this->bolt->id, 'qty' => '10', 'rate' => '100']],
    ])->assertCreated();
    $bill = $this->getJson($this->base.'/clients/'.$this->client->id.'/outstanding')->assertOk()->json('data.0');
    expect($bill['pending'])->toBe($inv->json('data.grand_total'));

    $cash = $this->getJson($this->base.'/ledgers?group_key=cash_in_hand')->json('data.0.id');
    $this->postJson($this->base.'/receipts', [
        'date' => '2026-12-14', 'cash_bank_ledger_id' => $cash, 'payment_mode' => 'cash',
        'items' => [['ledger_id' => $this->client->id, 'amount' => '500', 'allocations' => [['type' => 'against', 'bill_reference_id' => $bill['id'], 'amount' => '500']]]],
    ])->assertCreated()->assertJsonPath('data.voucher_number', 'RCT/26-27/0001');

    // The receipt view gets names, not just ids (party line, account, bill number, postings).
    $rct = $this->getJson($this->base.'/receipts')->json('data.0.id');
    $show = $this->getJson($this->base.'/receipts/'.$rct)->assertOk();
    expect($show->json('data.items.0.ledger_name'))->toBe($this->client->name)
        ->and($show->json('data.cash_bank_ledger.name'))->not->toBeEmpty()
        ->and($show->json('data.items.0.allocations.0.bill_no'))->toBe($inv->json('data.voucher_number'))
        ->and(array_column($show->json('data.entries'), 'ledger_name'))->toContain($this->client->name);

    // Redesigned receipt PDF (T-138) names the bill it settles.
    $data = app(VoucherPdf::class)->viewData($this->company, Voucher::query()->findOrFail($rct));
    expect($data['billNos'])->toBe([$bill['id'] => $inv->json('data.voucher_number')]);
    $pdf = $this->get($this->base.'/receipts/'.$rct.'/pdf')->assertOk();
    expect(substr((string) $pdf->getContent(), 0, 4))->toBe('%PDF');

    $this->getJson($this->base.'/clients/'.$this->client->id.'/outstanding')->assertJsonPath('meta.total_pending', '680.00');

    $tb = $this->getJson($this->base.'/reports/trial-balance?fy=2026-27')->assertOk()->json('meta.totals');
    expect($tb['debit'])->toBe($tb['credit']);
});

it('serves every report key', function () {
    $this->company->update(['gstin' => '24AAACC1206D1ZM']); // the GST returns need one
    $this->postJson($this->base.'/sales-invoices', [
        'date' => '2026-12-12', 'party_ledger_id' => $this->client->id,
        'items' => [['product_id' => $this->bolt->id, 'qty' => '1', 'rate' => '100']],
    ])->assertCreated();

    foreach ($this->getJson('/api/v1/reports')->assertOk()->json('data') as $report) {
        $this->getJson($this->base.'/reports/'.$report['key'].'?fy=2026-27')->assertOk()->assertJsonStructure(['data', 'meta' => ['title', 'columns']]);
    }
    $this->getJson($this->base.'/dashboard')->assertOk()->assertJsonStructure(['data' => ['tiles', 'charts']]);
});

it('lists the Tally and Miracle designs and prints a local, discounted, rounded invoice in them', function () {
    $codes = collect($this->getJson('/api/v1/invoice-templates')->assertOk()->json('data'))->pluck('code')->all();
    expect($codes)->toContain('tally', 'miracle');

    app(CurrentCompany::class)->set($this->company);
    $local = $this->party('Rajkot Buyer', 'customer', '24');
    app(CurrentCompany::class)->set(null);
    $id = $this->postJson($this->base.'/sales-invoices', [
        'date' => '2026-12-12', 'party_ledger_id' => $local->id, 'template' => 'tally', 'narration' => 'Test remarks',
        'items' => [
            ['product_id' => $this->bolt->id, 'qty' => '3', 'rate' => '33.33', 'discount_pct' => '5', 'description' => 'DIE NO 4321_06'],
            ['product_id' => $this->bolt->id, 'qty' => '1.5', 'rate' => '10.05'],
        ],
    ])->assertCreated()->assertJsonPath('data.template', 'tally')->json('data.id');

    foreach (['tally', 'miracle'] as $format) {
        $this->get($this->base."/sales-invoices/{$id}/pdf?format={$format}")->assertOk()->assertHeader('content-type', 'application/pdf');
    }
    $this->getJson($this->base."/sales-invoices/{$id}/pdf?format=nope")->assertStatus(422);
});

it('renders invoice PDFs in every design and a public share link', function () {
    $id = $this->postJson($this->base.'/sales-invoices', [
        'date' => '2026-12-12', 'party_ledger_id' => $this->client->id,
        'items' => [['product_id' => $this->bolt->id, 'qty' => '1', 'rate' => '100']],
    ])->json('data.id');

    foreach (InvoiceDesigns::codes() as $format) {
        $this->get($this->base."/sales-invoices/{$id}/pdf?format={$format}")->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    $url = $this->postJson($this->base."/sales-invoices/{$id}/share-link")->assertCreated()->json('data.url');
    $token = basename(parse_url($url, PHP_URL_PATH));
    app(CurrentCompany::class)->set(null);
    $this->get('/s/'.$token)->assertOk()->assertHeader('x-robots-tag', 'noindex, nofollow');

    SharedLink::query()->withoutGlobalScope('company')->where('token', $token)->update(['revoked_at' => now()]);
    $this->get('/s/'.$token)->assertStatus(410);
    $this->get('/s/'.str_repeat('a', 48))->assertStatus(410);
});

it('imports clients from the Excel template with row errors', function () {
    $this->get('/api/v1/import-templates/clients')->assertOk();

    $file = UploadedFile::fake()->createWithContent('clients.xlsx', (string) file_get_contents(base_path('tests/fixtures/clients_import.xlsx')));
    $import = $this->post($this->base.'/imports', ['type' => 'clients', 'file' => $file], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.summary.total', 3)
        ->assertJsonPath('data.summary.valid', 1);

    $this->postJson($this->base.'/imports/'.$import->json('data.id').'/commit')->assertOk()
        ->assertJsonPath('data.status', 'committed')
        ->assertJsonPath('data.summary.created', 1);
    $this->getJson($this->base.'/clients?search=Pune')->assertJsonPath('data.0.opening_balance', '2500.00');
});

it('updates company fields partially and accepts GST screen settings', function () {
    $this->putJson($this->base, ['city' => 'Rajkot'])->assertOk()
        ->assertJsonPath('data.city', 'Rajkot')
        ->assertJsonPath('data.name', $this->company->name);

    $sales = $this->postJson($this->base.'/ledgers', ['name' => 'Export Sales', 'group_id' => $this->getJson($this->base.'/groups')->collect('data')->firstWhere('system_key', 'sales')['id']])
        ->assertCreated()->json('data.id');

    $this->putJson($this->base.'/settings', [
        'gst_registration_type' => 'regular', 'show_hsn' => false,
        'default_sales_ledger_id' => $sales, 'default_purchase_ledger_id' => null,
    ])->assertOk()
        ->assertJsonPath('data.show_hsn', false)
        ->assertJsonPath('data.default_sales_ledger_id', $sales)
        ->assertJsonPath('data.gst_registration_type', 'regular');

    $id = $this->postJson($this->base.'/sales-invoices', [
        'date' => '2026-12-12', 'party_ledger_id' => $this->client->id,
        'items' => [['product_id' => $this->bolt->id, 'qty' => '1', 'rate' => '10']],
    ])->assertCreated()->json('data.id');
    expect(Voucher::query()->withoutGlobalScopes()->find($id)->main_ledger_id)->toBe($sales);
});

it('returns the low stock product list in the paginated envelope', function () {
    $this->getJson($this->base.'/products?low_stock=1')->assertOk()->assertJsonStructure(['data', 'meta' => ['total']]);
});

it('stores the user theme for web and app', function () {
    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.theme', 'aristo');
    $this->putJson('/api/v1/auth/me', ['theme' => 'aristo_dark'])->assertOk()->assertJsonPath('data.theme', 'aristo_dark');
    $this->putJson('/api/v1/auth/me', ['theme' => 'pink'])->assertStatus(422);
});

it('treats null optional numbers as defaults and stores product description', function () {
    $unit = $this->getJson('/api/v1/units')->json('data.0.id');
    $this->postJson($this->base.'/products', [
        'name' => 'Toyas', 'unit_id' => $unit, 'gst_rate' => '18', 'hsn_sac' => '9503', 'description' => 'Soft toy',
        'purchase_rate' => null, 'sales_rate' => '50', 'opening_qty' => null, 'opening_rate' => '50', 'min_stock_alert' => null,
    ])->assertCreated()
        ->assertJsonPath('data.purchase_rate', '0.0000')
        ->assertJsonPath('data.opening_qty', '0.000')
        ->assertJsonPath('data.description', 'Soft toy');
});

it('deletes a voucher Tally-style: postings gone, number not reused, audit copy kept (T-069)', function () {
    $id = $this->postJson($this->base.'/sales-invoices', [
        'date' => '2026-12-12', 'party_ledger_id' => $this->client->id,
        'items' => [['product_id' => $this->bolt->id, 'qty' => '10', 'rate' => '100']],
    ])->assertCreated()->json('data.id');

    $this->deleteJson($this->base.'/purchases/'.$id)->assertNotFound();
    $this->deleteJson($this->base.'/sales-invoices/'.$id)->assertNoContent();
    $this->getJson($this->base.'/sales-invoices/'.$id)->assertNotFound();
    $this->getJson($this->base.'/ledgers/'.$this->client->id.'/balance')->assertJsonPath('data.balance', '0.00');
    expect(Activity::query()->where('subject_id', $id)->where('event', 'deleted')->exists())->toBeTrue();

    $this->postJson($this->base.'/sales-invoices', [
        'date' => '2026-12-12', 'party_ledger_id' => $this->client->id,
        'items' => [['product_id' => $this->bolt->id, 'qty' => '1', 'rate' => '100']],
    ])->assertCreated()->assertJsonPath('data.voucher_number', 'INV/26-27/0002');
});

it('returns ledger balance type and list totals for vouchers, ledgers and products (T-059, T-106)', function () {
    $this->postJson($this->base.'/sales-invoices', [
        'date' => '2026-12-12', 'party_ledger_id' => $this->client->id,
        'items' => [['product_id' => $this->bolt->id, 'qty' => '10', 'rate' => '100']],
    ])->assertCreated();

    $this->getJson($this->base.'/ledgers/'.$this->client->id.'/balance?as_of=2026-12-31')
        ->assertOk()->assertJsonPath('data.balance_type', 'Dr')->assertJsonPath('data.amount', '1180.00');
    $this->getJson($this->base.'/sales-invoices')->assertOk()
        ->assertJsonPath('meta.totals.amount', '1180.00')->assertJsonPath('meta.totals.count', 1);
    $this->getJson($this->base.'/clients')->assertOk()
        ->assertJsonPath('meta.totals.debit', '1180.00')->assertJsonPath('data.0.balance_type', 'Dr');
    $this->getJson($this->base.'/products')->assertOk()->assertJsonStructure(['meta' => ['totals' => ['stock_value', 'count']]]);
});

it('uploads and removes the invoice QR and follows the company default design (T-075, T-076)', function () {
    $id = $this->postJson($this->base.'/sales-invoices', [
        'date' => '2026-12-12', 'party_ledger_id' => $this->client->id,
        'items' => [['product_id' => $this->bolt->id, 'qty' => '1', 'rate' => '100']],
    ])->assertCreated()->assertJsonPath('data.template', null)->json('data.id');

    $this->post($this->base.'/invoice-qr', ['qr' => UploadedFile::fake()->image('qr.png', 120, 120)], ['Accept' => 'application/json'])->assertOk();
    expect($this->getJson($this->base.'/settings')->json('data.invoice_qr_url'))->not->toBeNull();

    foreach (['tally', 'miracle'] as $design) {
        $this->putJson($this->base.'/settings', ['invoice_template' => $design])->assertOk();
        $this->get($this->base.'/sales-invoices/'.$id.'/pdf')->assertOk();
    }

    $this->deleteJson($this->base.'/invoice-qr')->assertOk();
    expect($this->getJson($this->base.'/settings')->json('data.invoice_qr_url'))->toBeNull();
});
