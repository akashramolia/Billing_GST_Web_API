<?php

declare(strict_types=1);

use App\Domain\Reports\ReportSummary;

$cols = fn (array $spec) => array_map(fn ($k, $t) => ['key' => $k, 'label' => ucfirst($k), 'type' => $t], array_keys($spec), $spec);

it('leads with the total and combines GST for sales reports', function () use ($cols) {
    $tiles = ReportSummary::build(
        $cols(['name' => 'text', 'qty_sold' => 'qty', 'qty_returned' => 'qty', 'qty' => 'qty', 'taxable' => 'money', 'cgst' => 'money', 'sgst' => 'money', 'igst' => 'money', 'total' => 'money']),
        ['taxable' => '9668.00', 'cgst' => '870.12', 'sgst' => '870.12', 'igst' => '0.00', 'total' => '11408.24', 'qty_sold' => '416.000', 'qty_returned' => '0.000', 'qty' => '416.000'],
    );

    expect(array_column($tiles, 'key'))->toBe(['total', 'taxable', 'total_gst', 'qty'])
        ->and($tiles[0]['value'])->toBe('11408.24')
        ->and($tiles[0]['label'])->toBe('Total amount')
        ->and($tiles[2]['value'])->toBe('1740.24')
        ->and($tiles[2]['sub'])->toBe('CGST 870.12 · SGST 870.12 · IGST 0.00')
        ->and($tiles[3]['label'])->toBe('Net quantity')
        ->and($tiles[3]['sub'])->toBe('416 sold · 0 returned');
});

it('shows debit, credit and difference for a trial balance', function () use ($cols) {
    $tiles = ReportSummary::build($cols(['name' => 'text', 'debit' => 'money', 'credit' => 'money']), ['debit' => '500.00', 'credit' => '450.00']);

    expect(array_column($tiles, 'key'))->toBe(['debit', 'credit', 'difference'])
        ->and($tiles[2]['value'])->toBe('50.00');
});

it('shows net profit or loss for profit and loss', function () use ($cols) {
    $tiles = ReportSummary::build($cols(['section' => 'text', 'name' => 'text', 'amount' => 'money']), ['gross_profit' => '1000.00', 'net_profit' => '-250.00', 'closing_stock' => '300.00', 'sections' => ['x' => '1']]);

    expect($tiles[0])->toMatchArray(['key' => 'net_profit', 'label' => 'Net loss', 'value' => '250.00'])
        ->and(array_column($tiles, 'key'))->toBe(['net_profit', 'gross_profit', 'closing_stock']);
});

it('leads with assets for a balance sheet', function () use ($cols) {
    $tiles = ReportSummary::build($cols(['side' => 'text', 'name' => 'text', 'amount' => 'money']), ['liabilities' => '900.00', 'assets' => '900.00', 'net_profit' => '120.00', 'closing_stock' => '50.00']);

    expect(array_column($tiles, 'key'))->toBe(['assets', 'liabilities', 'net_profit', 'closing_stock']);
});

it('shows closing and opening balance with Dr/Cr for a ledger', function () use ($cols) {
    $tiles = ReportSummary::build($cols(['date' => 'date', 'particulars' => 'text', 'debit' => 'money', 'credit' => 'money', 'balance' => 'text']), ['opening' => '-1500.00', 'debit' => '100.00', 'credit' => '0.00', 'closing' => '-1400.00', 'closing_label' => '1,400.00 Cr']);

    expect($tiles[0])->toMatchArray(['key' => 'closing', 'value' => '1,400.00 Cr', 'type' => 'text'])
        ->and($tiles[1]['value'])->toBe('1,500.00 Cr');
});

it('returns nothing without totals', function () use ($cols) {
    expect(ReportSummary::build($cols(['name' => 'text']), []))->toBe([]);
});
