<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Domain\Exceptions\DomainException;
use App\Domain\Import\MasterImporter;
use App\Filament\App\Support\LimitedPage;
use App\Filament\Support\Records;
use App\Models\Import;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Storage;
use UnitEnum;

/** Excel import of masters (module 21, T-120). */
class ImportData extends Page implements HasForms
{
    use InteractsWithForms;
    use LimitedPage;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUpTray;

    protected static string|UnitEnum|null $navigationGroup = 'Tools & utilities';

    protected static ?string $navigationParentItem = 'Data import & export';

    protected static ?string $navigationLabel = 'Import from Excel';

    protected static ?int $navigationSort = 2;

    protected static ?string $title = 'Import from Excel';

    protected string $view = 'filament.app.pages.import-data';

    /** @var array<string, mixed> */
    public array $data = ['type' => 'clients', 'mode' => 'valid_only', 'on_existing' => 'skip'];

    public ?int $importId = null;

    public static function roleNeeds(): string
    {
        return 'import.use';
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Grid::make(2)->schema([
                Select::make('type')->label('What to import')->required()->live()
                    ->options(['clients' => 'Clients', 'suppliers' => 'Suppliers', 'products' => 'Products', 'ledgers' => 'Ledgers with opening balances']),
                Select::make('mode')->required()->live()->options(['valid_only' => 'Import valid rows, skip bad ones', 'all_or_nothing' => 'All or nothing']),
                Select::make('on_existing')->label('If name already exists')->required()->live()->options(['skip' => 'Skip it', 'update' => 'Update it']),
                FileUpload::make('file')->label('Excel file (.xlsx)')->required()->disk('local')->directory('tmp-uploads')
                    ->acceptedFileTypes(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                    ->maxSize((int) config('billing.import_max_kb')),
            ]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('template')->label('Download template')->icon('heroicon-o-arrow-down-tray')->color('gray')
                ->url(fn () => route('api.import-template', ['type' => $this->data['type'] ?? 'clients'])),
        ];
    }

    public function check(MasterImporter $importer): void
    {
        $state = $this->getSchema('form')?->getState() ?? [];
        $tmp = (string) $state['file'];
        $company = Records::company();
        $path = 'imports/'.$company->id.'/'.bin2hex(random_bytes(12)).'.xlsx';
        Storage::disk('local')->move($tmp, $path);

        $import = Import::query()->create([
            'user_id' => auth()->id(), 'type' => $state['type'], 'file_path' => $path, 'mode' => $state['mode'],
            'status' => 'pending', 'summary' => ['on_existing' => $state['on_existing']],
        ]);
        try {
            $importer->validate($import);
        } catch (DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            return;
        }
        $this->importId = $import->id;
        $this->data['file'] = null;
    }

    /**
     * Writes the checked file. Not called `commit`: Livewire 4 maps `$wire.commit` to its own `$commit`
     * (a bare refresh), so `wire:click="commit"` sent an empty request and nothing was imported (Akash 22 Dec).
     *
     * @param  string|null  $onExisting  'skip' / 'update' from the buttons next to the preview; null = the
     *                                   "If name already exists" choice on screen (Akash 21-22 Dec).
     */
    public function importNow(MasterImporter $importer, ?string $onExisting = null): void
    {
        $import = Import::query()->findOrFail($this->importId);
        if (in_array($onExisting, ['skip', 'update'], true)) {
            $this->data['on_existing'] = $onExisting;
        }
        MasterImporter::applyChoices($import, $this->data['mode'] ?? null, $this->data['on_existing'] ?? null);
        try {
            $importer->commit($import);
            $s = $import->summary;
            $title = "Imported: {$s['created']} new, {$s['updated']} updated, {$s['skipped']} skipped";
            if ((int) $s['created'] + (int) $s['updated'] > 0) {
                Notification::make()->success()->title($title)->send();

                return;
            }
            Notification::make()->warning()->title($title)->body(self::nothingImportedHint($import))->persistent()->send();
        } catch (DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();
        }
    }

    /** Why a commit wrote nothing, in words the user can act on. */
    public static function nothingImportedHint(Import $import): string
    {
        $s = $import->summary ?? [];
        if ((int) ($s['existing'] ?? 0) > 0 && ($s['on_existing'] ?? 'skip') === 'skip') {
            return 'These names already exist, so they were skipped. Choose "Update it" under "If name already exists" and press Import now again to update them.';
        }

        return 'No row could be imported. See the errors below.';
    }

    public function getImport(): ?Import
    {
        return $this->importId ? Import::query()->find($this->importId) : null;
    }
}
