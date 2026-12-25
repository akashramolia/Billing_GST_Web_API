<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Filament\App\Pages\Dashboard;
use App\Filament\App\Pages\Tenancy\EditCompany;
use App\Filament\App\Pages\Tenancy\RegisterCompany;
use App\Filament\App\Support\LimitedPage;
use App\Filament\App\Support\LimitedResource;
use App\Http\Controllers\Web\PanelReportExportController;
use App\Http\Controllers\Web\PanelVoucherPdfController;
use Filament\Resources\Pages\Page as ResourcePage;

/** Which company pages of the web panel know about roles. */
final class PanelPages
{
    /** They check the role themselves; the dashboard opens for everyone and hides its figures. */
    private const OWN_CHECK = [Dashboard::class, EditCompany::class, RegisterCompany::class, PanelReportExportController::class, PanelVoucherPdfController::class];

    public static function decided(string $class): bool
    {
        if (in_array($class, self::OWN_CHECK, true) || ! class_exists($class)) {
            return in_array($class, self::OWN_CHECK, true);
        }
        if (is_subclass_of($class, ResourcePage::class)) {
            return in_array(LimitedResource::class, class_uses_recursive($class::getResource()), true);
        }

        return in_array(LimitedPage::class, class_uses_recursive($class), true);
    }
}
