<?php

declare(strict_types=1);

use App\Domain\Reports\FinalStatement;
use App\Pdf\InvoiceDesigns;

// T-213 (Akash 21 Dec): pickers never use another software's brand name; codes stay the same.
it('labels invoice designs and statement formats without other software brand names', function () {
    $labels = [...FinalStatement::FORMATS];
    foreach (InvoiceDesigns::ALL as [$name, $short]) {
        $labels[] = $name;
        $labels[] = $short;
    }

    foreach ($labels as $label) {
        expect(strtolower($label))->not->toContain('tally')->not->toContain('miracle');
    }

    expect(array_keys(FinalStatement::FORMATS))->toBe(['tally', 'miracle'])
        ->and(InvoiceDesigns::ALL)->toHaveKeys(['tally', 'miracle'])
        ->and(InvoiceDesigns::ALL['tally'][0])->toBe('Traditional (boxed, A4)')
        ->and(InvoiceDesigns::ALL['miracle'][0])->toBe('Memo style (A4)');
});
