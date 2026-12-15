<?php

declare(strict_types=1);

use App\Support\Money;

it('formats with Indian grouping', function () {
    expect(Money::format('1234567.8'))->toBe('12,34,567.80')
        ->and(Money::format('-999.5'))->toBe('-999.50')
        ->and(Money::format('100'))->toBe('100.00');
});

it('writes amounts in words', function () {
    expect(Money::inWords('1180.50'))->toBe('Rupees One Thousand One Hundred Eighty and Fifty Paise Only')
        ->and(Money::inWords('123456789'))->toBe('Rupees Twelve Crore Thirty Four Lakh Fifty Six Thousand Seven Hundred Eighty Nine Only');
});
