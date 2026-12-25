<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Actions\Backup\BackupExportActions;
use App\Filament\App\Support\LimitedPage;
use App\Filament\Support\Totals;
use App\Models\Company;
use App\Models\Export;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

/** Company backup (module 20): daily server backup note and the company data ZIP. YearlyBackup is the same for one year. */
class BackupExport extends Page implements HasTable
{
    use InteractsWithTable;
    use LimitedPage;

    /** Backups of one financial year instead of the whole company. */
    protected const YEARLY = false;

    protected static string|UnitEnum|null $navigationGroup = 'Tools & utilities';

    protected static ?string $navigationParentItem = 'Data backup & restore';

    protected static ?string $navigationLabel = 'Company backup';

    protected static ?int $navigationSort = 1;

    protected static ?string $title = 'Company backup';

    protected static ?string $slug = 'backup';

    protected string $view = 'filament.app.pages.backup-export';

    public static function roleNeeds(): string
    {
        return 'backup.use';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('export')->label('Back up this company (ZIP)')->icon(Heroicon::OutlinedArrowDownTray)
                ->action(function (): void {
                    /** @var Company $company */
                    $company = Filament::getTenant();
                    /** @var User $user */
                    $user = auth()->user();
                    app(BackupExportActions::class)->start($company, $user);
                    Notification::make()->success()->title('Preparing your company data')
                        ->body('The download link shows below when it is ready, usually within a minute or two.')->send();
                }),
        ];
    }

    public function table(Table $table): Table
    {
        $actions = app(BackupExportActions::class);

        return $table
            ->query(Export::query()->with('financialYear')->where('type', Export::TYPE_COMPANY_BACKUP)->whereNull('financial_year_id', not: static::YEARLY))
            ->defaultSort('id', 'desc')
            ->poll('5s')
            ->paginated([5, 10])
            ->emptyStateHeading('No downloads yet')
            ->emptyStateDescription('Use the button above. The ZIP has Excel files to read, and can be restored later.')
            ->columns([
                TextColumn::make('created_at')->label('Requested')->dateTime('d-m-Y h:i A'),
                TextColumn::make('financialYear.label')->label('Financial year')->visible(static::YEARLY),
                TextColumn::make('status')->badge()->summarize(Totals::count('Exports'))
                    ->state(fn (Export $record): string => $actions->toArray($record)['status'])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        Export::STATUS_PENDING, Export::STATUS_PROCESSING => 'Preparing',
                        Export::STATUS_DONE => 'Ready',
                        Export::STATUS_FAILED => 'Failed, try again',
                        default => 'Link expired',
                    })
                    ->color(fn (string $state): string => match ($state) {
                        Export::STATUS_DONE => 'success',
                        Export::STATUS_FAILED => 'danger',
                        Export::STATUS_PENDING, Export::STATUS_PROCESSING => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('expires_at')->label('Link works until')->dateTime('d-m-Y h:i A')->placeholder('—'),
            ])
            ->recordActions([
                Action::make('download')->label('Download')->icon(Heroicon::OutlinedArrowDownTray)
                    ->visible(fn (Export $record): bool => $record->isDownloadable())
                    ->url(fn (Export $record): ?string => $actions->downloadUrl($record)),
            ]);
    }
}
