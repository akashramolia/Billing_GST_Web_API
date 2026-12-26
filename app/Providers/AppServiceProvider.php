<?php

declare(strict_types=1);

namespace App\Providers;

use App\Actions\Account\PasswordActions;
use App\Domain\Accounting\MonthLockService;
use App\Domain\Inventory\FifoStockService;
use App\Domain\Saas\SignupAlert;
use App\Domain\TallySync\TallyOutbox;
use App\Http\Controllers\Web\OpenCompanyController;
use App\Http\Responses\LoginResponse;
use App\Support\Tenancy\CurrentCompany;
use Filament\Auth\Events\Registered as FilamentRegistered;
use Filament\Http\Controllers\RedirectToTenantController;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Registered;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(CurrentCompany::class, fn () => new CurrentCompany);
        $this->app->scoped(MonthLockService::class);
        $this->app->bind(RedirectToTenantController::class, OpenCompanyController::class);
        $this->app->bind(\Filament\Auth\Http\Responses\Contracts\LoginResponse::class, LoginResponse::class);
        // Shared, so VoucherService knows when the change it is saving comes from Tally itself.
        $this->app->scoped(TallyOutbox::class);
        $this->app->scoped(FifoStockService::class);
    }

    public function boot(): void
    {
        // Links in emails (reset password, verify) are built from APP_URL, never from the request's Host header (security review, Dec 2026).
        if ($this->app->isProduction()) {
            URL::forceRootUrl((string) config('app.url'));
            URL::forceScheme('https');
        }

        // Livewire stops uploads at 12 MB by default; a backup to restore can be larger. Every form still sets its own limit.
        config(['livewire.temporary_file_upload.rules' => ['required', 'file', 'max:'.config('billing.restore_max_kb')]]);

        // App tokens stop working after 90 days without use (SECURITY §2; security review, Dec 2026).
        Sanctum::authenticateAccessTokensUsing(
            fn ($token, bool $isValid): bool => $isValid && ($token->last_used_at ?? $token->created_at)?->gt(now()->subDays(90)) !== false,
        );

        // Rate limits (SECURITY §10).
        RateLimiter::for('api', fn (Request $r) => Limit::perMinute(120)->by($r->user()?->id ?: $r->ip()));
        // Per email and IP as SECURITY §2 says, plus a wider cap per IP (security review, Dec 2026).
        RateLimiter::for('auth', fn (Request $r) => [
            Limit::perMinute(5)->by('auth:'.Str::lower(trim((string) $r->input('email'))).'|'.$r->ip()),
            Limit::perMinute(20)->by('auth-ip:'.$r->ip()),
        ]);
        RateLimiter::for('exports', fn (Request $r) => Limit::perMinute(20)->by($r->user()?->id ?: $r->ip()));
        RateLimiter::for('reports', fn (Request $r) => Limit::perMinute(60)->by($r->user()?->id ?: $r->ip()));

        RateLimiter::for('tally', fn (Request $r) => Limit::perMinute(240)->by('tally:'.hash('sha256', (string) $r->bearerToken())));

        // Module 01/02: "password changed" email + audit on every reset path; sign-up email to the platform admins.
        Event::listen(PasswordReset::class, [PasswordActions::class, 'onReset']);
        Event::listen([Registered::class, FilamentRegistered::class], [SignupAlert::class, 'handle']);

        Model::preventLazyLoading(! $this->app->isProduction());
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());
    }
}
