<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Actions\Export\ExcelExportActions;
use App\Filament\App\Support\DateInput;
use App\Filament\App\Support\LimitedPage;
use App\Filament\App\Support\WorkingYear;
use App\Filament\Support\Records;
use App\Models\User;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Masters and entries as one Excel file, a sheet for each kind (module 20, "Data Export Excel" of the menu). */
class ExportExcel extends Page implements HasForms
{
    use InteractsWithForms;
    use LimitedPage;

    protected static ?string $title = 'Data Export Excel';

    protected static ?string $slug = 'export-excel';

    protected string $view = 'filament.app.pages.export-excel';

    /** @var array<string, mixed> */
    public array $data = [];

    public static function roleNeeds(): string
    {
        return 'backup.use';
    }

    public function mount(): void
    {
        $year = WorkingYear::get();
        $this->getSchema('form')?->fill([
            'sheets' => array_keys(ExcelExportActions::SHEETS),
            'from' => $year?->start_date->toDateString() ?? now()->startOfMonth()->toDateString(),
            'to' => $year?->end_date->toDateString() ?? now()->toDateString(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        $dated = fn (Get $get): bool => array_intersect(ExcelExportActions::DATED, (array) $get('sheets')) !== [];

        return $schema->statePath('data')->components([
            Section::make('What to export')->description('Each one becomes a sheet of the same Excel file.')->schema([
                CheckboxList::make('sheets')->hiddenLabel()->columns(4)->bulkToggleable()->live()->required()->options(ExcelExportActions::SHEETS),
                Grid::make(2)->schema([
                    DateInput::make('from')->label('Entries from')->required(),
                    DateInput::make('to')->label('Entries to')->required()->afterOrEqual('from'),
                ])->visible($dated),
            ]),
        ]);
    }

    public function download(ExcelExportActions $actions): ?StreamedResponse
    {
        try {
            return $actions->download(Records::company(), Records::as(auth()->user(), User::class), $this->getSchema('form')?->getState() ?? []);
        } catch (ValidationException $e) {
            Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();

            return null;
        }
    }
}
