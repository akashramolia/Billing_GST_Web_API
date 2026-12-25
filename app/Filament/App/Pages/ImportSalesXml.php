<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Domain\Exceptions\DomainException;
use App\Domain\Import\SalesXmlImporter;
use App\Filament\App\Support\LimitedPage;
use App\Filament\Support\Records;
use App\Models\Import;
use App\Models\User;
use BackedEnum;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use UnitEnum;

/**
 * Sales bills from an XML export of another accounting program (Tally-compatible "Import Data"
 * file), with a preview of every bill before anything is saved (module 21, T-217, Akash 24 Dec).
 */
class ImportSalesXml extends Page implements HasForms
{
    use InteractsWithForms;
    use LimitedPage;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentArrowUp;

    protected static string|UnitEnum|null $navigationGroup = 'Tools & utilities';

    protected static ?string $navigationParentItem = 'Data import & export';

    protected static ?string $navigationLabel = 'Import sales (XML)';

    protected static ?int $navigationSort = 3;

    protected static ?string $title = 'Import sales (XML)';

    protected string $view = 'filament.app.pages.import-sales-xml';

    /** @var array<string, mixed> */
    public array $data = ['mode' => 'valid_only'];

    public ?int $importId = null;

    public static function roleNeeds(): string
    {
        return 'import.use';
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Grid::make(2)->schema([
                // Livewire names the stored copy from the sniffed type, and a UTF-16 export sniffs as text/plain (.txt),
                // so keep the original name to check the extension (Akash 24 Dec, "Choose an .xml file" on a real export).
                FileUpload::make('file')->label('Sales XML file (.xml)')->required()->disk('local')->directory('tmp-uploads')
                    ->storeFileNamesIn('file_name')
                    ->acceptedFileTypes(['text/xml', 'application/xml', 'text/plain', 'application/octet-stream', '.xml'])
                    ->helperText('Export sales vouchers from your accounting software as XML (Data Interchange). Tally exports work as they are.')
                    ->maxSize((int) config('billing.import_max_kb')),
                Select::make('mode')->label('If some bills have problems')->required()->live()
                    ->options(['valid_only' => 'Import the good bills, skip the rest', 'all_or_nothing' => 'Import nothing']),
            ]),
        ]);
    }

    public function check(SalesXmlImporter $importer): void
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
            'user_id' => auth()->id(), 'type' => SalesXmlImporter::TYPE, 'file_path' => $path, 'mode' => $state['mode'],
            'status' => 'pending', 'summary' => [],
        ]);
        try {
            $importer->validate($import);
        } catch (DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

            return;
        }
        $this->importId = $import->id;
        $this->data['file'] = null;
        $this->data['file_name'] = null;
    }

    /** Saves the good bills of the checked file (not named `commit`: Livewire 4 reserves it). */
    public function importNow(SalesXmlImporter $importer): void
    {
        $import = Import::query()->where('type', SalesXmlImporter::TYPE)->findOrFail($this->importId);
        $import->forceFill(['mode' => in_array($this->data['mode'] ?? null, ['valid_only', 'all_or_nothing'], true) ? $this->data['mode'] : $import->mode])->save();
        /** @var User|null $user */
        $user = Auth::user();
        try {
            $importer->commit($import, $user);
            $s = $import->summary;
            $title = self::resultLine($s);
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

    public function getImport(): ?Import
    {
        return $this->importId ? Import::query()->where('type', SalesXmlImporter::TYPE)->find($this->importId) : null;
    }
}
