<?php

declare(strict_types=1);

namespace App\Actions\Masters;

use App\Domain\Exceptions\DomainException;
use App\Models\GstRate;
use App\Models\Product;
use App\Models\VoucherItem;
use App\Support\Money;

/** GST tax masters (T-246), used by web and API alike. A rate that is in use keeps its percentage; it can only be made inactive. */
final class GstRateActions
{
    /** @param array{rate?: string|int|null, name?: string|null, is_active?: bool|null} $data */
    public function save(array $data, ?GstRate $rate = null): GstRate
    {
        $rate ??= new GstRate;
        if (isset($data['rate'])) {
            $value = Money::of((string) $data['rate']);
            if ($value->isNegative() || $value->isGreaterThan(100)) {
                self::refuse('GST % must be between 0 and 100.');
            }
            $data['rate'] = Money::str($value);
            if ($rate->exists && $data['rate'] !== $rate->rate && $this->isUsed($rate)) {
                self::refuse(GstRate::short((string) $rate->rate).'% is used on products or bills. Add a new rate and make this one inactive.');
            }
            if (GstRate::query()->where('rate', $data['rate'])->when($rate->exists, fn ($q) => $q->whereKeyNot($rate->id))->exists()) {
                self::refuse(GstRate::short($data['rate']).'% is already in the list.');
            }
        }
        $rate->fill($data)->save();

        return $rate;
    }

    public function delete(GstRate $rate): void
    {
        if ($this->isUsed($rate)) {
            throw new DomainException(GstRate::short((string) $rate->rate).'% is used on products or bills. Make it inactive instead.', 'GST_RATE_IN_USE');
        }
        $rate->delete();
    }

    /** @phpstan-impure */
    public function isUsed(GstRate $rate): bool
    {
        return Product::withTrashed()->where('gst_rate', $rate->rate)->exists()
            || VoucherItem::query()->where('gst_rate', $rate->rate)->whereHas('voucher', fn ($q) => $q->where('company_id', $rate->company_id))->exists();
    }

    private static function refuse(string $message): never
    {
        throw new DomainException($message, 'VALIDATION_FAILED', ['rate' => [$message]]);
    }
}
