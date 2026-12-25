<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Filament\App\Pages\Auth\Register;
use App\Filament\App\Pages\Tenancy\EditCompany;
use App\Filament\App\Pages\Tenancy\RegisterCompany;
use App\Filament\App\Support\PanelMenu;
use App\Filament\App\Support\WorkingYearMenuAction;
use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Support\ChangePasswordAction;
use App\Filament\Support\InitialsAvatar;
use App\Filament\Support\ThemeMenuAction;
use App\Http\Controllers\Web\PanelReportExportController;
use App\Http\Controllers\Web\PanelVoucherPdfController;
use App\Http\Middleware\ApplyUserTheme;
use App\Http\Middleware\EnsurePanelRole;
use App\Http\Middleware\SetCurrentCompanyFromTenant;
use App\Models\Company;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationBuilder;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/** Subscriber web panel at /billing/app (D1, D8). Tenant = company. */
class AppPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('app')
            ->path('app')
            ->brandName('Aristo: Billing & GST')
            ->login()
            ->registration(Register::class)
            ->passwordReset()
            ->emailChangeVerification()
            ->emailVerification()
            ->userMenuItems([WorkingYearMenuAction::make(), ThemeMenuAction::make(), ChangePasswordAction::make()])
            ->profile(EditProfile::class, isSimple: true)
            ->defaultAvatarProvider(InitialsAvatar::class)
            ->colors(['primary' => Color::hex('#1B27C1'), 'warning' => Color::hex('#EA8B0F'), 'gray' => Color::Slate])
            ->maxContentWidth(Width::Full)
            ->sidebarCollapsibleOnDesktop()
            ->sidebarWidth('18.5rem')
            ->databaseNotifications(false)
            ->tenant(Company::class, slugAttribute: 'slug')
            ->tenantRegistration(RegisterCompany::class)
            ->tenantProfile(EditCompany::class)
            ->tenantMenuItems([
                Action::make('companies')->label('List of companies')->icon(Heroicon::OutlinedBuildingOffice2)->url(fn (): string => url('app'))
                    ->visible(fn (): bool => (auth()->user()?->accessibleCompanies()->count() ?? 0) > 1),
            ])
            // The menu is our own view (PanelMenu): Filament's knows two levels and leaves every group open.
            ->navigation(fn (NavigationBuilder $builder): NavigationBuilder => $builder)
            ->renderHook(PanelsRenderHook::SIDEBAR_NAV_START, fn (): string => Filament::getTenant() === null ? '' : view('filament.app.menu', ['nodes' => PanelMenu::nodes()])->render())
            ->discoverResources(in: app_path('Filament/App/Resources'), for: 'App\Filament\App\Resources')
            ->discoverPages(in: app_path('Filament/App/Pages'), for: 'App\Filament\App\Pages')
            ->discoverWidgets(in: app_path('Filament/App/Widgets'), for: 'App\Filament\App\Widgets')
            ->middleware([
                DisableBladeIconComponents::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                AuthenticateSession::class,
                SubstituteBindings::class,
                DispatchServingFilamentEvent::class,
            ])
            ->middleware([ApplyUserTheme::class], isPersistent: true)
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): string => view('filament.theme-head')->render())
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): string => view('filament.app.date-input-script')->render())
            ->renderHook(PanelsRenderHook::BODY_START, fn (): string => view('filament.impersonation-banner')->render())
            ->renderHook(PanelsRenderHook::TENANT_MENU_AFTER, fn (): string => view('filament.app.working-year')->render())
            ->authMiddleware([
                Authenticate::class,
            ])
            ->authenticatedTenantRoutes(function (): void {
                Route::get('vouchers/{voucher}/pdf', PanelVoucherPdfController::class)->name('voucher.pdf');
                Route::get('reports/{key}/export/{format}', PanelReportExportController::class)->middleware('throttle:exports')->name('report.export');
            })
            ->tenantMiddleware([
                SetCurrentCompanyFromTenant::class,
                EnsurePanelRole::class,
            ], isPersistent: true);
    }
}
