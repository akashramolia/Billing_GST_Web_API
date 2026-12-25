<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\FinancialYears;

use App\Domain\Access\Access;
use App\Filament\App\Support\LimitedResource;
use App\Filament\Support\Totals;
use App\Models\FinancialYear;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/** T-051: list financial years, create the next one, lock/unlock. */
class FinancialYearResource extends Resource
{
    use LimitedResource;

    protected static ?string $model = FinancialYear::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static string|UnitEnum|null $navigationGroup = 'Tools & utilities';

    protected static ?int $navigationSort = 7;

    protected static ?string $modelLabel = 'financial year';

    protected static ?string $slug = 'financial-years';

    public static function roleArea(): string
    {
        return 'company';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('start_date', 'desc')
            ->columns([
                TextColumn::make('label')->label('Year'),
                TextColumn::make('start_date')->label('From')->date('d-m-Y')->summarize(Totals::count('Years')),
                TextColumn::make('end_date')->label('To')->date('d-m-Y'),
                TextColumn::make('vouchers_count')->counts('vouchers')->label('Vouchers'),
                IconColumn::make('is_locked')->label('Locked')->boolean(),
            ])
            ->recordActions([
                Action::make('lock')->label('Lock')->icon(Heroicon::OutlinedLockClosed)->color('warning')
                    ->visible(fn (FinancialYear $record): bool => ! $record->is_locked)
                    ->requiresConfirmation()->modalDescription('No vouchers can be added, edited or cancelled in a locked year.')
                    ->action(function (FinancialYear $record): void {
                        $record->update(['is_locked' => true]);
                        Notification::make()->success()->title("{$record->label} locked")->send();
                    }),
                Action::make('unlock')->label('Unlock')->icon(Heroicon::OutlinedLockOpen)
                    ->visible(fn (FinancialYear $record): bool => $record->is_locked && Access::owner())
                    ->requiresConfirmation()
                    ->action(function (FinancialYear $record): void {
                        $record->update(['is_locked' => false]);
                        Notification::make()->success()->title("{$record->label} unlocked")->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageFinancialYears::route('/')];
    }
}
