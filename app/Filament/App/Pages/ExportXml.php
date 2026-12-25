<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Actions\Export\BooksXmlExportActions;
use App\Enums\VoucherType;
use App\Filament\App\Support\LimitedPage;
use App\Filament\App\Support\WorkingYear;
use App\Filament\Support\Records;
use App\Models\User;
use BackedEnum;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/** Masters and entries of any kind as one XML file (module 20, T-272, Akash 25 Dec "import and export all type of XML"). */
class ExportXml extends Page implements HasForms
{
    use InteractsWithForms;
    use LimitedPage;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentArrowDown;

    protected static string|UnitEnum|null $navigationGroup = 'Tools & utilities';

    protected static ?string $navigationParentItem = 'Data import & export';

    protected static ?string $navigationLabel = 'Export XML';

    protected static ?int $navigationSort = 4;

    protected static ?string $title = 'Export XML';

    protected static ?string $slug = 'export-xml';

    protected string $view = 'filament.app.pages.export-xml';

    /** @var array<string, mixed> */
    public array $data = [];

    public static function roleNeeds(): string
    {
        return 'backup.use';
    }

    public static function planFeature(): string
    {
        return 'xml_transfer';
    }

    public function mount(): void
    {
        $year = WorkingYear::get();
        $this->getSchema('form')?->fill([
            'types' => array_column(VoucherType::cases(), 'value'), 'masters' => true, 'openings' => false, 'own_types' => false,
            'from' => $year?->start_date->toDateString() ?? now()->startOfMonth()->toDateString(),
            'to' => $year?->end_date->toDateString() ?? now()->toDateString(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make('Entries')->description('To bring the file into another company here, export at most 1,000 entries at a time, for example month by month.')->schema([
                Grid::make(2)->schema([
                    DatePicker::make('from')->label('From')->required(),
                    DatePicker::make('to')->label('To')->required()->afterOrEqual('from'),
                ]),
                CheckboxList::make('types')->label('Kinds of entries')->columns(4)->bulkToggleable()
                    ->options(fn (): array => collect(VoucherType::cases())->mapWithKeys(fn (VoucherType $t) => [$t->value => $t->label()])->all()),
            ]),
            Section::make('Masters')->schema([
                Checkbox::make('masters')->label('All masters: groups, ledgers, clients, suppliers, units and items')->live()
                    ->helperText('Without this, the file has only the masters that its entries use.'),
                Checkbox::make('openings')->label('With opening balances and opening stock')->visible(fn (Get $get): bool => (bool) $get('masters'))
                    ->helperText('For a new, empty company. In a company that already has them, importing them again would change them.'),
                Checkbox::make('own_types')->label('Use separate voucher types named "Aristo …"')
                    ->helperText('Tick this if your accounting software changes the bill numbers on import. Separate types keep the numbers as they are here.'),
            ]),
        ]);
    }

    public function download(BooksXmlExportActions $actions): ?StreamedResponse
    {
        $state = $this->getSchema('form')?->getState() ?? [];
        try {
            return $actions->download(Records::company(), Records::as(auth()->user(), User::class), $state);
        } catch (ValidationException $e) {
            Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();

            return null;
        }
    }
}
