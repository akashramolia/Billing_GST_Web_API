<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Domain\Exceptions\DomainException;
use App\Domain\Import\OnlineSalesImporter;
use App\Filament\App\Support\LimitedPage;
use App\Filament\Support\Records;
use App\Models\Import;
use App\Models\User;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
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

/** A month of sales less returns of a marketplace, state-wise, with a preview before anything is saved (module 31, Akash 25 Dec). */
abstract class ImportOnlineSales extends Page implements HasForms
{
    use InteractsWithForms;
    use LimitedPage;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingBag;

    protected static string|UnitEnum|null $navigationGroup = 'Tools & utilities';

    protected static ?string $navigationParentItem = 'Data import & export';

    protected string $view = 'filament.app.pages.import-online-sales';

    /** @var array<string, mixed> */
    public array $data = ['reduce_stock' => false];

    public ?int $importId = null;

    abstract protected static function importer(): OnlineSalesImporter;

    /** @return list<FileUpload> the files of this marketplace; the first one is named "file" */
    abstract protected function fileFields(): array;

    protected static function upload(string $name): FileUpload
    {
        return FileUpload::make($name)->disk('local')->directory('tmp-uploads')
            ->acceptedFileTypes(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
            ->maxSize((int) config('billing.import_max_kb'));
    }

    public static function roleNeeds(): string
    {
        return 'import.use';
    }

    public static function planFeature(): string
    {
        return 'online_sales';
    }

    public function mount(): void
    {
        $this->data['month'] = CarbonImmutable::now()->subMonthNoOverflow()->format('Y-m');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Grid::make(2)->schema([
                Select::make('month')->label('Month')->required()->selectablePlaceholder(false)
                    ->options(fn (): array => collect(range(1, 24))->mapWithKeys(function (int $i): array {
                        $m = CarbonImmutable::now()->startOfMonth()->subMonthsNoOverflow($i);

                        return [$m->format('Y-m') => $m->format('F Y')];
                    })->all()),
                Toggle::make('reduce_stock')->label('Reduce stock')->inline(false)
                    ->helperText('Turn on only if you also buy under names like "Product HSN 6109@5%".'),
                ...$this->fileFields(),
            ]),
        ]);
    }

    public function check(): void
    {
        $state = $this->getSchema('form')?->getState() ?? [];
        $path = 'imports/'.Records::company()->id.'/'.bin2hex(random_bytes(12)).'.xlsx';
        Storage::disk('local')->move((string) $state['file'], $path);
        $hasReturns = $this->keepReturns($state, $path);
        $this->importId = null;
        $this->data['file'] = $this->data['returns_file'] = null;
        $importer = static::importer();
        $import = $importer->start($path, (string) $state['month'], (bool) ($state['reduce_stock'] ?? false), self::user(), $hasReturns);
        try {
            $importer->validate($import);
        } catch (DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

            return;
        }
        $this->importId = $import->id;
    }

    /** Keeps a separate return file, when the marketplace has one. @param array<string, mixed> $state */
    protected function keepReturns(array $state, string $path): bool
    {
        return false;
    }

    /** Saves the checked month (not named `commit`: Livewire 4 reserves it). */
    public function importNow(): void
    {
        $importer = static::importer();
        $import = Import::query()->where('type', $importer::TYPE)->findOrFail($this->importId);
        try {
            $done = $importer->commit($import, self::user());
            Notification::make()->success()->title(self::resultLine($done->summary ?? []))->send();
        } catch (DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();
        }
    }

    /** "Saved 12 bills. 1 was already in your books." @param array<string, mixed> $s */
    public static function resultLine(array $s): string
    {
        $created = (int) ($s['created'] ?? 0);
        $skipped = (int) ($s['skipped'] ?? 0);

        return 'Saved '.$created.' '.($created === 1 ? 'bill' : 'bills').'.'.($skipped > 0 ? " {$skipped} already in your books." : '');
    }

    public function getImport(): ?Import
    {
        return $this->importId ? Import::query()->where('type', static::importer()::TYPE)->find($this->importId) : null;
    }

    private static function user(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }
}
