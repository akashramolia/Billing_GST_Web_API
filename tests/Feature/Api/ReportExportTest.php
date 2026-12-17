<?php

declare(strict_types=1);

use App\Support\Tenancy\CurrentCompany;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;

/** Report redesign (T-150..T-152): summary tiles, drill-down ids, branded PDF and formatted XLSX. */
beforeEach(function () {
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user);
    $this->client = $this->party('Mumbai Traders', 'customer', '27');
    $this->bolt = $this->product('Bolt', '18', '200', '7');
    app(CurrentCompany::class)->set(null);
    Sanctum::actingAs($this->user);
    $this->base = '/api/v1/companies/'.$this->company->id;
    $this->postJson($this->base.'/sales-invoices', [
        'date' => '2026-12-12', 'party_ledger_id' => $this->client->id,
        'items' => [['product_id' => $this->bolt->id, 'qty' => '120', 'rate' => '12', 'discount_pct' => '5']],
    ])->assertCreated();
});

it('returns summary tiles and the customer ledger id', function () {
    $res = $this->getJson($this->base.'/reports/sales-register-customer?fy=2026-27')->assertOk();

    expect($res->json('data.0.ledger_id'))->toBe($this->client->id)
        ->and($res->json('meta.row_count'))->toBe(1)
        ->and($res->json('meta.summary.0'))->toMatchArray(['key' => 'total', 'value' => '1614.24', 'type' => 'money'])
        ->and(array_column($res->json('meta.summary'), 'key'))->toContain('total_gst');
});

it('exports a formatted spreadsheet with a SUBTOTAL totals row', function () {
    $res = $this->get($this->base.'/reports/sales-register-customer?fy=2026-27&export=xlsx')->assertOk();
    expect($res->headers->get('Content-Type'))->toContain('spreadsheetml');

    $file = tempnam(sys_get_temp_dir(), 'rpt').'.xlsx';
    file_put_contents($file, $res->streamedContent());
    $ws = IOFactory::load($file)->getActiveSheet();
    @unlink($file);

    expect($ws->getCell('A1')->getValue())->toBe($this->company->name)
        ->and($ws->getCell('B6')->getValue())->toBe('Customer')
        ->and($ws->getCell('B7')->getValue())->toBe('Mumbai Traders')
        ->and($ws->getCell('B8')->getValue())->toBe('TOTAL')
        ->and((string) $ws->getCell('J8')->getValue())->toStartWith('=SUBTOTAL(9,J7:J7)')
        ->and($ws->getCell('J7')->getValue())->toEqual(1614.24)
        ->and($ws->getFreezePane())->toBe('C7')
        ->and($ws->getAutoFilter()->getRange())->toBe('A6:J7');
});

it('exports a branded PDF', function () {
    $res = $this->get($this->base.'/reports/trial-balance?fy=2026-27&export=pdf')->assertOk();

    expect($res->headers->get('Content-Type'))->toBe('application/pdf')
        ->and(substr((string) $res->getContent(), 0, 4))->toBe('%PDF');
});
