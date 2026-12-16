<?php

declare(strict_types=1);

namespace App\Filament\App\Support;

use App\Models\FinancialYear;
use App\Support\Tenancy\CurrentCompany;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Support\Icons\Heroicon;

/** "Financial year" item in the user (avatar) menu: switch the year the panel works in (the app's year picker). */
final class WorkingYearMenuAction
{
    public static function make(): Action
    {
        return Action::make('workingYear')
            ->label(fn (): string => 'Financial year '.(WorkingYear::get()?->label ?? ''))
            ->icon(Heroicon::OutlinedCalendarDays)
            ->visible(fn (): bool => app(CurrentCompany::class)->id() !== null)
            ->modalHeading('Choose the financial year')
            ->modalDescription('The dashboard, voucher lists, reports and numbering open in this year. You can still pick other dates in a report.')
            ->modalSubmitActionLabel('Switch')
            ->modalWidth('sm')
            ->fillForm(fn (): array => ['year' => WorkingYear::id()])
            ->schema([
                Select::make('year')->hiddenLabel()->required()->native(false)->selectablePlaceholder(false)
                    ->options(fn (): array => WorkingYear::options()),
            ])
            ->action(function (array $data, $livewire): void {
                $year = FinancialYear::query()->find((int) $data['year']);
                if ($year !== null) {
                    WorkingYear::set($year);
                }
                // Reload so every list and widget picks up the new year.
                $livewire->js('window.location.reload()');
            });
    }
}
