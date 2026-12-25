<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Saas\Features;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Plan extends Model
{
    protected $fillable = ['code', 'name', 'price', 'interval', 'limits', 'is_active', 'sort'];

    protected function casts(): array
    {
        return ['limits' => 'array', 'is_active' => 'boolean', 'price' => 'decimal:2'];
    }

    /** Is the feature (a key of Features::ALL) part of this plan? "*" means every feature, also later ones. */
    public function includes(string $feature): bool
    {
        $features = $this->limits['features'] ?? ['*'];

        return in_array('*', $features, true) || in_array($feature, $features, true);
    }

    /** max_companies or max_users; null = no limit. */
    public function limit(string $name): ?int
    {
        $max = $this->limits[$name] ?? null;

        return $max === null || $max === '' ? null : (int) $max;
    }

    public function priceText(): string
    {
        if ($this->price === null || (float) $this->price === 0.0) {
            return 'Free';
        }

        return '₹'.Money::format($this->price, str_ends_with((string) $this->price, '.00') ? 0 : 2).' a '.($this->interval === 'month' ? 'month' : 'year');
    }

    public function featureText(): string
    {
        $labels = array_filter(Features::ALL, fn (string $key): bool => $this->includes($key), ARRAY_FILTER_USE_KEY);

        return match (count($labels)) {
            0 => 'Basic', count(Features::ALL) => 'Everything', default => implode(', ', $labels),
        };
    }

    /** @return HasMany<Account, $this> */
    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }
}
