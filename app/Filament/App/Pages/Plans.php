<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Domain\Access\Permissions;
use App\Domain\Saas\Features;
use App\Filament\App\Support\LimitedPage;
use App\Filament\Support\Records;
use App\Models\Account;
use App\Models\Plan;
use App\Models\User;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use UnitEnum;

/** Tools & utilities → Plans (module 32): what each plan includes. Web only; the mobile app never mentions plans. */
class Plans extends Page
{
    use LimitedPage;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static string|UnitEnum|null $navigationGroup = 'Tools & utilities';

    protected static ?int $navigationSort = 11;

    protected static ?string $slug = 'plans';

    protected string $view = 'filament.app.pages.plans';

    public static function roleNeeds(): string
    {
        return Permissions::OWNER;
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        /** @var Account $account */
        $account = Records::as(auth()->user(), User::class)->account()->with('plan')->firstOrFail();
        /** @var Collection<int, Plan> $plans */
        $plans = Plan::query()->where('is_active', true)->where('audience', Plan::SUBSCRIBER)->orderBy('sort')->get();
        $limit = fn (string $name) => fn (Plan $p): string => (string) ($p->limit($name) ?? 'No limit');

        return [
            'current' => $account->plan,
            'plans' => $plans,
            'groupPlans' => Plan::query()->where('is_active', true)->where('audience', Plan::GROUP_ADMIN)->orderBy('sort')->get(),
            'used' => ['companies' => $account->companies()->count(), 'users' => $account->users()->count()],
            'rows' => [
                'Price' => $plans->map(fn (Plan $p): string => $p->priceText()),
                'Companies' => $plans->map($limit('max_companies')),
                'Users, with the owner' => $plans->map($limit('max_users')),
                'Sales, purchase, vouchers and stock' => $plans->map(fn (): bool => true),
                'GSTR-1, GSTR-3B and all other reports' => $plans->map(fn (): bool => true),
                ...collect(Features::ALL)->mapWithKeys(fn (string $label, string $key): array => [$label => $plans->map(fn (Plan $p): bool => $p->includes($key))])->all(),
            ],
            'support' => (string) config('billing.support_email'),
        ];
    }
}
