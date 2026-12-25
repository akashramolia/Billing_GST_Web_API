<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Actions\Backup\BackupExportActions;
use App\Filament\Support\Records;
use App\Models\FinancialYear;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/** Yearly backup (module 20, T-244): one financial year with its opening balances, as a ZIP that can be restored alone. */
class YearlyBackup extends BackupExport
{
    protected const YEARLY = true;

    protected static ?string $navigationLabel = 'Yearly backup';

    protected static ?int $navigationSort = 2;

    protected static ?string $title = 'Yearly backup';

    protected static ?string $slug = 'backup-year';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportYear')->label('Back up one year (ZIP)')->icon(Heroicon::OutlinedArrowDownTray)
                ->modalSubmitActionLabel('Back up')
                ->schema(fn (): array => [
                    Select::make('financial_year_id')->label('Financial year')->required()
                        ->options(fn () => FinancialYear::query()->orderByDesc('start_date')->pluck('label', 'id'))
                        ->default(fn () => FinancialYear::query()->orderByDesc('start_date')->value('id')),
                ])
                ->action(function (array $data): void {
                    $year = FinancialYear::query()->findOrFail((int) $data['financial_year_id']);
                    app(BackupExportActions::class)->start(Records::company(), Records::as(auth()->user(), User::class), $year);
                    Notification::make()->success()->title('Preparing the backup of '.$year->label)
                        ->body('The download link shows below when it is ready, usually within a minute or two.')->send();
                }),
        ];
    }
}
