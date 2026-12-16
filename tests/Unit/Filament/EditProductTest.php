<?php

declare(strict_types=1);

use App\Filament\App\Resources\Products\Pages\EditProduct;

/** The saved rate ("18.00" from the decimal column) must match a GST % option key ("18") on edit. */
it('fills the GST % select with the saved rate', function (string $saved, string $option) {
    expect(EditProduct::fillData(['gst_rate' => $saved])['gst_rate'])->toBe($option)
        ->and(array_keys(collect(config('billing.gst_rates'))->mapWithKeys(fn ($r) => [$r => $r])->all()))->toContain($option);
})->with([
    ['18.00', '18'],
    ['5.00', '5'],
    ['12.00', '12'],
    ['28.00', '28'],
    ['0.00', '0'],
]);

it('leaves a missing rate alone', function () {
    expect(EditProduct::fillData(['name' => 'Bolt']))->toBe(['name' => 'Bolt']);
});
