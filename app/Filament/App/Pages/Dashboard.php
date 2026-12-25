<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Domain\Access\Access;
use Filament\Pages\Dashboard as BaseDashboard;

class Dashboard extends BaseDashboard
{
    public function getSubheading(): ?string
    {
        return Access::can('dashboard.view') ? null : 'Welcome. Open the screens you work with from the menu.';
    }

    public function getColumns(): int|array
    {
        return 2;
    }
}
