<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Domain\Exceptions\DomainException;
use App\Domain\Import\BooksXmlImporter;
use App\Domain\Import\SalesXmlImporter;
use App\Filament\App\Support\LimitedPage;
use App\Filament\Support\Records;
use App\Models\Import;
use App\Models\User;
use BackedEnum;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use UnitEnum;

/**
 * An XML export of another accounting program (Tally-compatible "Import Data" file), with a preview before anything is
 * saved: everything in the file (T-272, Akash 25 Dec) or its sales bills only (T-217, Akash 24 Dec). Module 21.
 */
class ImportSalesXml extends Page implements HasForms
{
    use InteractsWithForms;
    use LimitedPage;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentArrowUp;

    protected static string|UnitEnum|null $navigationGroup = 'Tools & utilities';

    protected static ?string $navigationParentItem = 'Data import & export';

    protected static ?string $navigationLabel = 'Import XML';

    protected static ?int $navigationSort = 3;

    protected static ?string $title = 'Import XML';

    protected string $view = 'filament.app.pages.import-sales-xml';

    /** @var array<string, mixed> */
    public array $data = ['what' => 'all', 'mode' => 'valid_only', 'openings' => true];

    public ?int $importId = null;

    public static function roleNeeds(): string
    {
        return 'import.use';
    }

    public static function planFeature(): string
    {
        return 'xml_transfer';
    }

    public function mount(): void
    {
        if (request()->query('only') === 'sales') {
            $this->data['what'] = 'sales';
        }
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Grid::make(2)->schema([
                Select::make('what')->label('What to import')->required()->live()
                    ->options(['all' => 'Everything in the file', 'sales' => 'Sales bills only'])
                    ->helperText(fn (Get $get): string => $get('what') === 'sales'
                        ? 'Only sales bills. New clients and products are added with them.'
                        : 'Ledgers, items, sales, purchases, receipts, payments, journals, contra, credit and debit notes, challans and stock journals.')
                    ->afterStateUpdated(fn () => $this->importId = null),
                Select::make('mode')->label('If something has problems')->required()->live()
                    ->options(['valid_only' => 'Import the good ones, skip the rest', 'all_or_nothing' => 'Import nothing']),
                // Livewire names the stored copy from the sniffed type, and a UTF-16 export sniffs as text/plain (.txt),
                // so keep the original name to check the extension (Akash 24 Dec, "Choose an .xml file" on a real export).
                FileUpload::make('file')->label('XML file (.xml)')->required()->disk('local')->directory('tmp-uploads')
                    ->storeFileNamesIn('file_name')
                    ->acceptedFileTypes(['text/xml', 'application/xml', 'text/plain', 'application/octet-stream', '.xml'])
                    ->helperText('Export from your accounting software as XML (Data Interchange). Tally exports work as they are.')
                    ->maxSize((int) config('billing.import_max_kb')),
                Checkbox::make('openings')->label('Bring opening balances and opening stock')->visible(fn (Get $get): bool => $get('what') !== 'sales')
                    ->live()->afterStateUpdated(fn () => $this->importId = null) // the check has to run again
                    ->helperText('Used only for ledgers and items that are new or have no opening balance here yet.'),
            ]),
        ]);
    }

    public function check(): void
    {
        $state = $this->getSchema('form')?->getState() ?? [];
        $tmp = (string) $state['file'];
        $original = (string) ($state['file_name'] ?? $tmp);
        if (strtolower(pathinfo($original, PATHINFO_EXTENSION)) !== 'xml') {
            Storage::disk('local')->delete($tmp);
            Notification::make()->danger()->title('Choose an .xml file.')->send();

            return;
        }
        $company = Records::company();
        $path = 'imports/'.$company->id.'/'.bin2hex(random_bytes(12)).'.xml';
        Storage::disk('local')->move($tmp, $path);

        $import = Import::query()->create([
            'user_id' => auth()->id(), 'type' => $state['what'] === 'sales' ? SalesXmlImporter::TYPE : BooksXmlImporter::TYPE, 'file_path' => $path, 'mode' => $state['mode'],
            'status' => 'pending', 'summary' => $state['what'] === 'sales' ? [] : ['openings' => (bool) ($state['openings'] ?? false)],
        ]);
        try {
            $this->importer($import)->validate($import);
        } catch (DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

            return;
        }
        $this->importId = $import->id;
        $this->data['file'] = null;
        $this->data['file_name'] = null;
    }

    private function importer(Import $import): SalesXmlImporter|BooksXmlImporter
    {
        return app($import->type === SalesXmlImporter::TYPE ? SalesXmlImporter::class : BooksXmlImporter::class);
    }

    /** Saves the good part of the checked file (not named `commit`: Livewire 4 reserves it). */
    public function importNow(): void
    {
        $import = $this->getImport() ?? abort(404);
        $import->forceFill(['mode' => in_array($this->data['mode'] ?? null, ['valid_only', 'all_or_nothing'], true) ? $this->data['mode'] : $import->mode])->save();
        /** @var User|null $user */
        $user = Auth::user();
        try {
            $this->importer($import)->commit($import, $user);
            $s = $import->summary;
            $title = $import->type === SalesXmlImporter::TYPE ? self::resultLine($s) : self::booksLine($s);
            (int) $s['created'] > 0
                ? Notification::make()->success()->title($title)->send()
                : Notification::make()->warning()->title($title)->persistent()->send();
        } catch (DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();
        }
    }

    /** "Imported 12 bills. 1 skipped (1 already in your books)." @param array<string, mixed> $s */
    public static function resultLine(array $s): string
    {
        $created = (int) ($s['created'] ?? 0);
        $skipped = (int) ($s['skipped'] ?? 0);
        $already = (int) ($s['already_in_books'] ?? 0);
        $line = 'Imported '.$created.' '.($created === 1 ? 'bill' : 'bills').'.';
        if ($skipped > 0) {
            $line .= ' '.$skipped.' skipped'.($already > 0 ? ' ('.$already.' already in your books)' : '').'.';
        }

        return $line;
    }

    /** "Imported 40 entries, 5 new ledgers and 1 new item. 3 already in your books. 2 skipped." @param array<string, mixed> $s */
    public static function booksLine(array $s): string
    {
        $count = fn (int $n, string $one, string $many): string => $n.' '.($n === 1 ? $one : $many);
        $entries = array_sum(array_map(fn (array $k) => in_array($k['kind'], ['Ledger', 'Item'], true) ? 0 : $k['ready'], $s['kinds'] ?? []));
        $line = 'Imported '.$count($entries, 'entry', 'entries').', '.$count(count($s['new_ledgers'] ?? []), 'new ledger', 'new ledgers').' and '.$count(count($s['new_products'] ?? []), 'new item', 'new items').'.';
        $already = (int) ($s['existing'] ?? 0);
        $skipped = (int) ($s['invalid'] ?? 0) + (int) ($s['left_out'] ?? 0);

        return $line.($already > 0 ? " {$already} already in your books." : '').($skipped > 0 ? " {$skipped} skipped." : '');
    }

    public function getImport(): ?Import
    {
        return $this->importId ? Import::query()->whereIn('type', [SalesXmlImporter::TYPE, BooksXmlImporter::TYPE])->find($this->importId) : null;
    }
}
