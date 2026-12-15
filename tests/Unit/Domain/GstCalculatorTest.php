<?php

declare(strict_types=1);

use App\Domain\Gst\GstCalculator;
use App\Domain\Gst\LineInput;

// Known-answer cases: docs/TESTING.md §3.
it('computes intra-state CGST + SGST', function () {
    $l = (new GstCalculator)->line(new LineInput('10', '100', '0', '18'), false);
    expect((string) $l->taxable)->toBe('1000.00')
        ->and((string) $l->cgst)->toBe('90.00')
        ->and((string) $l->sgst)->toBe('90.00')
        ->and((string) $l->igst)->toBe('0.00')
        ->and((string) $l->total)->toBe('1180.00');
});

it('computes inter-state IGST', function () {
    $l = (new GstCalculator)->line(new LineInput('10', '100', '0', '18'), true);
    expect((string) $l->igst)->toBe('180.00')->and((string) $l->cgst)->toBe('0.00')->and((string) $l->total)->toBe('1180.00');
});

it('applies discount before tax', function () {
    $l = (new GstCalculator)->line(new LineInput('10', '100', '10', '18'), false);
    expect((string) $l->discountAmount)->toBe('100.00')->and((string) $l->taxable)->toBe('900.00')->and((string) $l->cgst)->toBe('81.00');
});

it('rounds each half separately (odd paisa case)', function () {
    $l = (new GstCalculator)->line(new LineInput('3', '33.33', '0', '5'), false);
    expect((string) $l->taxable)->toBe('99.99')->and((string) $l->cgst)->toBe('2.50')->and((string) $l->sgst)->toBe('2.50')->and((string) $l->total)->toBe('104.99');
});

it('rounds grand total to the rupee', function () {
    $g = new GstCalculator;
    $down = $g->totals([$g->line(new LineInput('1', '99.50', '0', '18'), true)], true);
    expect((string) $down->beforeRound)->toBe('117.41')->and((string) $down->roundOff)->toBe('-0.41')->and((string) $down->grandTotal)->toBe('117.00');
    $up = $g->totals([$g->line(new LineInput('1', '1000.51', '0', '0'), true)], true);
    expect((string) $up->roundOff)->toBe('0.49')->and((string) $up->grandTotal)->toBe('1001.00');
    $none = $g->totals([$g->line(new LineInput('1', '99.50', '0', '18'), true)], false);
    expect((string) $none->roundOff)->toBe('0.00')->and((string) $none->grandTotal)->toBe('117.41');
});

it('back-calculates tax-inclusive rates', function () {
    $l = (new GstCalculator)->line(new LineInput('1', '118', '0', '18', true), false);
    expect((string) $l->taxable)->toBe('100.00')->and((string) $l->total)->toBe('118.00');
});

it('matches the shared GST vectors used by the mobile app', function () {
    $g = new GstCalculator;
    $data = json_decode((string) file_get_contents(__DIR__.'/../../fixtures/gst_vectors.json'), true);
    foreach ($data['cases'] as $case) {
        $lines = array_map(fn ($l) => $g->line(new LineInput($l['qty'], $l['rate'], $l['disc'], $l['gst']), (bool) $case['inter']), $case['lines']);
        $t = $g->totals($lines, true);
        $got = ['taxable' => (string) $t->taxable, 'cgst' => (string) $t->cgst, 'sgst' => (string) $t->sgst, 'igst' => (string) $t->igst, 'round_off' => (string) $t->roundOff, 'grand' => (string) $t->grandTotal];
        foreach ($case['expect'] as $key => $value) {
            expect($got[$key])->toBe($value, $case['name'].' '.$key);
        }
    }
});
