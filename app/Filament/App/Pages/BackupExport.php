<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Actions\Backup\BackupExportActions;
use App\Filament\Support\Totals;
use App\Models\Company;
use App\Models\Export;
use App\Models\User;
use BackedEnum;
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

/** Backup & export (module 20; the app's Settings → Backup & export): daily server backup note and company data ZIP. */
class BackupExport extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBoxArrowDown;

    protected static string|UnitEnum|null $navigationGroup = 'Tools & utilities';

    protected static ?string $navigationLabel = 'Backup & Excel export';

    protected static ?int $navigationSort = 3;

    protected static ?string $title = 'Backup & export';

    protected static ?string $slug = 'backup';

    protected string $view = 'filament.app.pages.backup-export';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('export')->label('Download company data (ZIP)')->icon(Heroicon::OutlinedArrowDownTray)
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
            ->query(Export::query()->where('type', Export::TYPE_COMPANY_BACKUP))
            ->defaultSort('id', 'desc')
            ->poll('5s')
            ->paginated([5, 10])
            ->emptyStateHeading('No downloads yet')
            ->emptyStateDescription('Use "Download company data (ZIP)" to get an Excel copy of all your records.')
            ->columns([
                TextColumn::make('created_at')->label('Requested')->dateTime('d-m-Y h:i A'),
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
