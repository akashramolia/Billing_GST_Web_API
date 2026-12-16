<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\FinancialYears\Pages;

use App\Domain\Accounting\CompanyProvisioner;
use App\Filament\App\Resources\FinancialYears\FinancialYearResource;
use App\Models\Company;
use App\Models\FinancialYear;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;

class ManageFinancialYears extends ManageRecords
{
    protected static string $resource = FinancialYearResource::class;

    protected function getHeaderActions(): array
    {
        $latest = FinancialYear::query()->orderByDesc('start_date')->first();
        $next = $latest ? CarbonImmutable::parse($latest->end_date)->addDay() : null;

        return [
            Action::make('next')
                ->label($next ? 'Create FY '.$next->year.'-'.substr((string) ($next->year + 1), 2) : 'Create next year')
                ->icon(Heroicon::OutlinedPlus)
                ->visible($next !== null)
                ->requiresConfirmation()
                ->modalDescription('Voucher numbering starts again from 1 in the new year.')
                ->action(function () use ($next): void {
                    /** @var Company $company */
                    $company = Filament::getTenant();
                    $fy = app(CompanyProvisioner::class)->createFinancialYear($company, $next);
                    Notification::make()->success()->title("Financial year {$fy->label} created")->send();
                }),
        ];
    }
}
