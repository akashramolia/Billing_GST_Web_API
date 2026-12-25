<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Saas\Features;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Plan extends Model
{
    /** Who holds the plan: a business, or a group admin for all the subscribers they manage. */
    public const SUBSCRIBER = 'subscriber';

    public const GROUP_ADMIN = 'group_admin';

    /** @var array<string, mixed> */
    protected $attributes = ['audience' => self::SUBSCRIBER];

    protected $fillable = ['code', 'name', 'audience', 'price', 'interval', 'limits', 'is_active', 'sort'];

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

    /** max_companies, max_users or max_subscribers; null = no limit. */
    public function limit(string $name): ?int
    {
        $max = $this->limits[$name] ?? null;

        return $max === null || $max === '' ? null : (int) $max;
    }

    /** Plan of a new sign-up; "free" also after it is renamed. */
    public static function basic(): self
    {
        return self::query()->where('code', 'free')->firstOrFail();
    }

    /**
     * Active plans (of one audience, or all), plus the one in use, for a dropdown.
     *
     * @return array<int, string>
     */
    public static function options(?string $audience = null, ?int $current = null): array
    {
        return self::query()->where(fn (Builder $q) => $q->where('is_active', true)->when($audience, fn (Builder $q) => $q->where('audience', $audience)))
            ->orWhere('id', $current)->orderBy('sort')->pluck('name', 'id')->all();
    }

    public function forGroupAdmins(): bool
    {
        return $this->audience === self::GROUP_ADMIN;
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
            0 => 'Billing, vouchers, stock and reports', count(Features::ALL) => 'Everything', default => implode(', ', $labels),
        };
    }

    /** @return HasMany<Account, $this> */
    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }
}
