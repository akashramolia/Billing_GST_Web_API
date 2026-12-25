<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Domain\Exceptions\DomainException;
use App\Domain\Import\MeeshoImporter;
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

/** A month of Meesho sales less returns, state-wise, with a preview before anything is saved (module 30, T-260, Akash 25 Dec). */
class ImportMeesho extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingBag;

    protected static string|UnitEnum|null $navigationGroup = 'Tools & utilities';

    protected static ?string $navigationParentItem = 'Data import & export';

    protected static ?string $navigationLabel = 'Import Meesho sales';

    protected static ?int $navigationSort = 4;

    protected static ?string $title = 'Import Meesho sales';

    protected string $view = 'filament.app.pages.import-meesho';

    /** @var array<string, mixed> */
    public array $data = ['reduce_stock' => false];

    public ?int $importId = null;

    public function mount(): void
    {
        $this->data['month'] = CarbonImmutable::now()->subMonthNoOverflow()->format('Y-m');
    }

    public function form(Schema $schema): Schema
    {
        $file = fn (string $name): FileUpload => FileUpload::make($name)->disk('local')->directory('tmp-uploads')
            ->acceptedFileTypes(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
            ->maxSize((int) config('billing.import_max_kb'));

        return $schema->statePath('data')->components([
            Grid::make(2)->schema([
                Select::make('month')->label('Month')->required()->selectablePlaceholder(false)
                    ->options(fn (): array => collect(range(1, 24))->mapWithKeys(function (int $i): array {
                        $m = CarbonImmutable::now()->startOfMonth()->subMonthsNoOverflow($i);

                        return [$m->format('Y-m') => $m->format('F Y')];
                    })->all()),
                Toggle::make('reduce_stock')->label('Reduce stock')->inline(false)
                    ->helperText('Turn on only if you also buy under names like "Product HSN 6109@5%".'),
                $file('file')->label('Sales file (tcs_sales.xlsx)')->required()
                    ->helperText('From the Meesho supplier panel: Payments, Download, GST report. Unzip it first.'),
                $file('returns_file')->label('Sales return file (tcs_sales_return.xlsx)')
                    ->helperText('Leave empty only if the month had no returns.'),
            ]),
        ]);
    }

    public function check(MeeshoImporter $importer): void
    {
        $state = $this->getSchema('form')?->getState() ?? [];
        $path = 'imports/'.Records::company()->id.'/'.bin2hex(random_bytes(12)).'.xlsx';
        Storage::disk('local')->move((string) $state['file'], $path);
        $hasReturns = ! empty($state['returns_file']);
        if ($hasReturns) {
            Storage::disk('local')->move((string) $state['returns_file'], MeeshoImporter::returnsPath($path));
        }
        $this->importId = null;
        $this->data['file'] = $this->data['returns_file'] = null;
        $import = $importer->start($path, (string) $state['month'], $hasReturns, (bool) ($state['reduce_stock'] ?? false), self::user());
        try {
            $importer->validate($import);
        } catch (DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

            return;
        }
        $this->importId = $import->id;
    }

    /** Saves the checked month (not named `commit`: Livewire 4 reserves it). */
    public function importNow(MeeshoImporter $importer): void
    {
        $import = Import::query()->where('type', MeeshoImporter::TYPE)->findOrFail($this->importId);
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
        return $this->importId ? Import::query()->where('type', MeeshoImporter::TYPE)->find($this->importId) : null;
    }

    private static function user(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }
}
