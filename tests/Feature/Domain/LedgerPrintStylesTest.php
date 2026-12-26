<?php

declare(strict_types=1);

use App\Domain\Reports\ReportRegistry;
use App\Enums\VoucherType;
use App\Exports\ReportExporter;
use App\Models\AccountGroup;
use App\Models\Ledger;
use App\Pdf\LedgerPdf;
use App\Support\Money;
use Carbon\CarbonImmutable;

/**
 * T-281: the ledger report PDF prints in a Traditional layout (Akash's Aditya Engimach sample) or a
 * Memo style layout (his Dynamatic party statement), picked per print or as the company default.
 */
beforeEach(function () {
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user, '24', ['name' => 'Shree Forge Works', 'address' => "Plot 13/B, Survey 281/1\nShapar", 'city' => 'Rajkot', 'pincode' => '360024']);
    $this->client = $this->party('Kaveri Engineering Private Limited');
    $this->client->update(['address' => 'Plot 5, Survey 80, Near Synergy Transformers', 'city' => 'Rajkot', 'pincode' => '360311']);
    $this->bank = Ledger::query()->create(['name' => 'ICICI 2330', 'group_id' => AccountGroup::idForKey('bank_accounts')]);
    $this->product = $this->product('Turning Jobwork', '18', '100000', '10');
    $this->filters = ['ledger_id' => $this->client->id, 'from' => '2026-04-01', 'to' => '2026-11-30'];
    /** $n bills and receipts spread over the period, like a busy jobwork party. */
    $this->book = function (int $n): void {
        for ($i = 0; $i < $n; $i++) {
            $date = CarbonImmutable::parse('2026-04-05')->addDays($i * 2)->toDateString();
            if ($i % 3 === 2) {
                $this->voucher(VoucherType::Receipt, ['date' => $date, 'party_ledger_id' => $this->client->id, 'cash_bank_ledger_id' => $this->bank->id, 'payment_mode' => 'bank',
                    'narration' => 'NEFT-FBPT2619827279'.$i.'-KAVERI ENGINEERING PVT LTD-FAST', 'items' => [['ledger_id' => $this->client->id, 'amount' => (string) (30000 + 97 * $i)]]], $this->user);
            } else {
                $this->voucher(VoucherType::Sales, ['date' => $date, 'party_ledger_id' => $this->client->id, 'items' => [['product_id' => $this->product->id, 'qty' => (string) (10 + $i % 7), 'rate' => (string) (2900 + 13 * $i)]]], $this->user);
            }
        }
    };
});

it('prints the Traditional layout with page totals carried over and the closing balance', function () {
    ($this->book)(120);
    [$rows, $meta] = ReportRegistry::make('ledger')->run($this->filters + ['style' => 'tally']);
    $plan = app(LedgerPdf::class)->traditional($rows);
    expect(count($plan['pages']))->toBeGreaterThan(1);

    // Every page but the last carries its running totals; the next page brings them forward.
    foreach ($plan['pages'] as $i => $p) {
        if ($i > 0) {
            expect($p['forward'])->toBe($plan['pages'][$i - 1]['carry']);
        }
    }
    expect($plan['pages'][count($plan['pages']) - 1]['carry'])->toBeNull();
    expect($plan['end']['debit'])->toBe(Money::format($meta['totals']['debit']));
    expect($plan['end']['closing'])->toBe(Money::format($meta['totals']['closing']))->and($plan['end']['closing_side'])->toBe('By');
    // Receipts read "By ICICI 2330", bills "To" the sales ledger; the date shows only when it changes.
    $all = collect($plan['pages'])->flatMap(fn ($p) => $p['rows']);
    expect($all->firstWhere('type', 'Receipt')['side'])->toBe('By')->and($all->firstWhere('type', 'Receipt')['account'])->toBe('ICICI 2330');
    expect($all->firstWhere('type', 'Sales')['side'])->toBe('To');

    // What dompdf prints is the plan: one planned page, one printed page.
    $printer = app(LedgerPdf::class);
    $pdf = $printer->render($this->company, $rows, $meta, 'tally');
    expect($pdf->getDomPDF()->getCanvas()->get_page_count())->toBe(count($printer->lastPlan['pages']));
    expect(substr((string) app(ReportExporter::class)->pdf($this->company, $rows, $meta)->output(), 0, 4))->toBe('%PDF');
});

it('prints the Memo style layout with credit and debit sides and the closing balance on the smaller side', function () {
    ($this->book)(150);
    [$rows, $meta] = ReportRegistry::make('ledger')->run($this->filters + ['style' => 'miracle']);
    $plan = app(LedgerPdf::class)->memo($rows);
    expect(count($plan['pages']))->toBeGreaterThan(1);

    $pairs = collect($plan['pages'])->flatten(1);
    $credit = $pairs->pluck(0)->filter()->values();
    $debit = $pairs->pluck(1)->filter()->values();
    expect($credit->first()['text'])->toBe('BRct')->and($debit->first()['text'])->toBe('Sale');
    expect($debit->get(1))->toHaveKey('bill');
    expect($plan['end'][1][0]['text'])->toBe('DB Closing Balance');
    expect($plan['end'][2][0]['amount'])->toBe($plan['end'][2][1]['amount']);

    $printer = app(LedgerPdf::class);
    $pdf = $printer->render($this->company, $rows, $meta, 'miracle');
    expect($pdf->getDomPDF()->getCanvas()->get_page_count())->toBe(count($printer->lastPlan['pages']));
});

it('puts the opening balance on its own side in both layouts', function () {
    $this->client->update(['opening_balance' => '104902', 'opening_type' => 'dr']);
    ($this->book)(4);
    [$rows] = ReportRegistry::make('ledger')->run($this->filters);
    $memo = app(LedgerPdf::class)->memo($rows);
    expect($memo['pages'][0][0][1])->toMatchArray(['amount' => '104902.00', 'text' => 'DB Opening Balance']);
    $trad = app(LedgerPdf::class)->traditional($rows);
    expect($trad['pages'][0]['rows'][0])->toMatchArray(['side' => 'To', 'account' => 'Opening Balance', 'debit' => '1,04,902.00']);
});

it('uses the company default when no layout is picked, and Standard keeps the old report', function () {
    ($this->book)(3);
    $this->company->settings = array_merge($this->company->settings ?? [], ['ledger_print_style' => 'miracle']);
    $this->company->save();
    expect(LedgerPdf::styleFor($this->company, null))->toBe('miracle')
        ->and(LedgerPdf::styleFor($this->company, 'tally'))->toBe('tally')
        ->and(LedgerPdf::styleFor($this->company, 'nonsense'))->toBe('standard');

    [$rows, $meta] = ReportRegistry::make('ledger')->run($this->filters + ['style' => 'standard']);
    $html = view('pdf.reports.generic', ['company' => $this->company, 'rows' => $rows, 'meta' => $meta, 'logo' => null, 'address' => ''])->render();
    expect($html)->toContain('Ledger Book');
    expect(app(ReportExporter::class)->pdf($this->company, $rows, $meta)->getDomPDF()->getCanvas()->get_page_count())->toBe(1);
});

it('serves both layouts through the API report export and saves the company default', function () {
    ($this->book)(6);
    $token = $this->user->createToken('t')->plainTextToken;
    $base = '/api/v1/companies/'.$this->company->id;
    foreach (['tally', 'miracle', 'standard'] as $style) {
        $this->withToken($token)->get($base.'/reports/ledger?'.http_build_query($this->filters + ['style' => $style, 'export' => 'pdf']))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
    }
    $this->withToken($token)->get($base.'/reports/ledger?'.http_build_query($this->filters + ['style' => 'fancy', 'export' => 'pdf']))->assertStatus(422);
    $this->withToken($token)->putJson($base.'/settings', ['ledger_print_style' => 'tally'])->assertOk()->assertJsonPath('data.ledger_print_style', 'tally');
    $this->withToken($token)->putJson($base.'/settings', ['ledger_print_style' => 'fancy'])->assertStatus(422);
});

it('writes preview PDFs when asked', function () {
    $dir = getenv('LEDGER_PREVIEW_DIR');
    if (! $dir) {
        $this->markTestSkipped('Set LEDGER_PREVIEW_DIR to write preview PDFs.');
    }
    $this->client->update(['opening_balance' => '104902', 'opening_type' => 'dr']);
    ($this->book)(130);
    foreach (['tally' => 'Traditional', 'miracle' => 'Memo style', 'standard' => 'Standard'] as $style => $name) {
        [$rows, $meta] = ReportRegistry::make('ledger')->run($this->filters + ['style' => $style]);
        file_put_contents($dir.'/Ledger - '.$name.'.pdf', app(ReportExporter::class)->pdf($this->company, $rows, $meta)->output());
    }
    expect(true)->toBeTrue();
});
