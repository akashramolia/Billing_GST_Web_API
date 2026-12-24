<?php

declare(strict_types=1);

namespace App\Providers;

use App\Actions\Account\PasswordActions;
use App\Domain\Accounting\MonthLockService;
use App\Domain\Saas\SignupAlert;
use App\Support\Tenancy\CurrentCompany;
use Filament\Auth\Events\Registered as FilamentRegistered;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Registered;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(CurrentCompany::class, fn () => new CurrentCompany);
        $this->app->scoped(MonthLockService::class);
    }

    public function boot(): void
    {
        // Rate limits (SECURITY §10).
        RateLimiter::for('api', fn (Request $r) => Limit::perMinute(120)->by($r->user()?->id ?: $r->ip()));
        RateLimiter::for('auth', fn (Request $r) => Limit::perMinute(10)->by($r->ip()));
        RateLimiter::for('exports', fn (Request $r) => Limit::perMinute(20)->by($r->user()?->id ?: $r->ip()));
        RateLimiter::for('reports', fn (Request $r) => Limit::perMinute(60)->by($r->user()?->id ?: $r->ip()));

        // Module 01/02: "password changed" email + audit on every reset path; sign-up email to the platform admins.
        Event::listen(PasswordReset::class, [PasswordActions::class, 'onReset']);
        Event::listen([Registered::class, FilamentRegistered::class], [SignupAlert::class, 'handle']);

        Model::preventLazyLoading(! $this->app->isProduction());
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());
    }
}
