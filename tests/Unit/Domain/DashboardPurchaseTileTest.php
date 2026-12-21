<?php

declare(strict_types=1);

use App\Domain\Reports\Dashboard;
use Brick\Math\BigDecimal;

/** Akash 21 Dec: the dashboard showed 1,57,500 while the Purchase Register showed 1,68,000. */
it('shows total purchase as the Purchase Register does, with debit notes under it', function () {
    $tile = Dashboard::purchaseTile(BigDecimal::of('168000.00'), BigDecimal::of('10500.00'));

    expect($tile['value'])->toBe('168000.00')
        ->and($tile['sub'])->toBe('Debit notes ₹ 10,500.00 · net ₹ 1,57,500.00');
});

it('adds no line when there are no debit notes', function () {
    expect(Dashboard::purchaseTile(BigDecimal::of('5000.00'), BigDecimal::zero()))->not->toHaveKey('sub');
});
