<?php

declare(strict_types=1);

use App\Domain\Reports\ReportRegistry;
use App\Enums\VoucherType;
use App\Exports\ReportExporter;
use App\Pdf\InvoiceDesigns;
use App\Pdf\VoucherPdf;

/**
 * T-216: header and footer fixed on every printed page (Akash 23 Dec).
 * A 40-line bill like Akash's NT/8 sample runs onto more pages with the header in a repeated <thead>,
 * the footer fixed to the page bottom and the totals once, on the last page.
 */
beforeEach(function () {
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user, '24', ['gstin' => '24AAYFN8855C1ZQ']);
    $this->company->settings = array_merge($this->company->settings ?? [], ['bank_details' => 'TEST BANK A/C 000', 'invoice_terms' => '1. Goods once sold will not be taken back.']);
    $this->company->save();
    $this->client = $this->party('Radhe Pump Industries');
    $this->product = $this->product('Turning Jobwork', '18', '1000', '100');
    $line = fn (int $n) => ['product_id' => $this->product->id, 'qty' => (string) (1 + $n % 9), 'rate' => '280', 'description' => 'V-6 ROTOR '.$n];
    $this->long = $this->voucher(VoucherType::Sales, ['date' => '2026-11-30', 'party_ledger_id' => $this->client->id, 'items' => array_map($line, range(1, 40))], $this->user);
    $this->short = $this->voucher(VoucherType::Sales, ['date' => '2026-11-30', 'party_ledger_id' => $this->client->id, 'items' => array_map($line, range(1, 2))], $this->user);
});

it('repeats the header and keeps one totals block on every invoice design', function () {
    $pdfs = app(VoucherPdf::class);
    $data = $pdfs->viewData($this->company, $this->long);
    foreach (InvoiceDesigns::ALL as $code => [, , $view]) {
        $html = view($view, $data + ['frame' => ['footer' => 80, 'filler' => 0, 'footer_only' => false]])->render();
        $thead = strtolower(substr($html, (int) strpos($html, '<thead>'), (int) strpos($html, '</thead>') - (int) strpos($html, '<thead>')));
        expect($thead)->toContain(strtolower($this->company->name))->toContain(strtolower($this->long->voucher_number));
        expect(substr_count($html, 'id="pdf-footer"'))->toBe(1);
        expect(substr_count($html, 'id="pdf-end"'))->toBe(1);

        expect($pdfs->render($this->company, $this->long, $code)->getDomPDF()->getCanvas()->get_page_count())->toBeGreaterThan(1, $code);
        expect($pdfs->render($this->company, $this->short, $code)->getDomPDF()->getCanvas()->get_page_count())->toBe(1, $code);
    }
});

it('renders only the footer for the measuring pass', function () {
    $data = app(VoucherPdf::class)->viewData($this->company, $this->long);
    foreach (InvoiceDesigns::ALL as $code => [, , $view]) {
        $html = view($view, $data + ['frame' => ['footer' => 0, 'filler' => 0, 'footer_only' => true]])->render();
        expect($html)->toContain('id="pdf-footer"')->not->toContain('id="pdf-items"')->not->toContain('id="pdf-end"');
    }
});

it('repeats the company and title block on report pages', function () {
    [$rows, $meta] = ReportRegistry::make('sales-register')->run(['from' => '2026-04-01', 'to' => '2027-03-31']);
    $html = view('pdf.reports.generic', ['company' => $this->company, 'rows' => $rows, 'meta' => $meta, 'logo' => null, 'address' => ''])->render();
    $thead = substr($html, (int) strpos($html, '<thead>'), (int) strpos($html, '</thead>') - (int) strpos($html, '<thead>'));
    expect($thead)->toContain($this->company->name)->toContain($meta['title']);
    expect(substr((string) app(ReportExporter::class)->pdf($this->company, $rows, $meta)->output(), 0, 4))->toBe('%PDF');
});
