<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Domain\Exceptions\DomainException;
use App\Domain\Purchases\ChargeLedgers;
use App\Domain\Purchases\PurchaseBillImporter;
use App\Filament\App\Support\DateInput;
use App\Filament\App\Support\LimitedPage;
use App\Filament\App\Support\VoucherLinks;
use App\Filament\Support\Records;
use App\Models\Ledger;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Models\Voucher;
use BackedEnum;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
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

/** Billing → Purchase → Purchase bill from PDF (module 29, T-247): choose the PDF, check what was read, save. */
class PurchaseFromPdf extends Page implements HasForms
{
    use InteractsWithForms;
    use LimitedPage;

    protected static ?string $slug = 'purchase-from-pdf';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentArrowUp;

    protected static string|UnitEnum|null $navigationGroup = 'Billing';

    protected static ?string $navigationParentItem = 'Purchase';

    protected static ?string $navigationLabel = 'Purchase bill from PDF';

    protected static ?int $navigationSort = 2;

    protected static ?string $title = 'Purchase bill from PDF';

    protected string $view = 'filament.app.pages.purchase-from-pdf';

    /** @var array<string, mixed> */
    public array $data = [];

    /** The bill that was read and is being checked; empty while no file is open. @var array<string, mixed> */
    public array $bill = [];

    public string $fileName = '';

    /** The purchase saved last, to open it. */
    public ?int $savedId = null;

    public static function roleNeeds(): string
    {
        return 'purchases.create';
    }

    public static function planFeature(): string
    {
        return 'purchase_pdf';
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            FileUpload::make('file')->label('Purchase bill (PDF)')->required()->disk('local')->directory('tmp-uploads')
                ->storeFileNamesIn('file_name')->acceptedFileTypes(['application/pdf'])
                ->helperText('The PDF made by the supplier\'s billing software. A photo or scan of a bill cannot be read.')
                ->maxSize((int) config('billing.import_max_kb')),
        ]);
    }

    public function head(Schema $schema): Schema
    {
        return $schema->statePath('bill')->components([
            Grid::make(['default' => 1, 'sm' => 2, 'xl' => 5])->schema([
                TextInput::make('supplier.name')->label('Supplier')->required()->maxLength(150)->live(onBlur: true)
                    ->datalist(fn (): array => Ledger::query()->where('party_type', 'supplier')->where('is_active', true)->orderBy('name')->pluck('name')->all())
                    ->columnSpan(['default' => 1, 'xl' => 2]),
                TextInput::make('bill_no')->label('Supplier bill no.')->required()->maxLength(50)->live(onBlur: true),
                DateInput::make('bill_date')->label('Bill date')->live(onBlur: true),
                DateInput::make('date')->label('Purchase date')->required()->live(onBlur: true),
            ]),
        ]);
    }

    public function readPdf(PurchaseBillImporter $importer): void
    {
        $state = $this->getSchema('form')?->getState() ?? [];
        $path = (string) $state['file'];
        $this->savedId = null;
        try {
            $this->bill = $importer->read(Records::company(), (string) Storage::disk('local')->get($path));
            $this->fileName = (string) ($state['file_name'] ?? '');
        } catch (DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();
        } finally {
            Storage::disk('local')->delete($path);
            $this->data = ['file' => null, 'file_name' => null];
        }
    }

    public function removeLine(int $line): void
    {
        unset($this->bill['items'][$line]);
        $this->bill['items'] = array_values($this->bill['items']);
    }

    /** Books the line to a charges ledger instead of a product, or back. */
    public function toggleCharge(int $line): void
    {
        if (isset($this->bill['items'][$line])) {
            $this->bill['items'][$line]['charge'] = ! ($this->bill['items'][$line]['charge'] ?? false);
            $this->bill['items'][$line]['ledger'] = null; // the one that fits
        }
    }

    public function saveBill(PurchaseBillImporter $importer): void
    {
        $this->getSchema('head')?->validate();
        /** @var User|null $user */
        $user = Auth::user();
        try {
            $voucher = $importer->save(Records::company(), PurchaseBillImporter::draft($this->bill), $user);
        } catch (DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

            return;
        }
        $this->bill = [];
        $this->savedId = $voucher->id;
        Notification::make()->success()->title('Saved as '.$voucher->voucher_number)->send();
    }

    public function discard(): void
    {
        $this->bill = [];
    }

    /** @return array<string, mixed> */
    public function check(): array
    {
        return app(PurchaseBillImporter::class)->check(Records::company(), PurchaseBillImporter::draft($this->bill));
    }

    public function saved(): ?Voucher
    {
        return $this->savedId === null ? null : Voucher::query()->with('party')->find($this->savedId);
    }

    public function voucherUrl(int $id): ?string
    {
        return VoucherLinks::edit(Voucher::query()->findOrFail($id));
    }

    /** @return list<string> */
    public function productNames(): array
    {
        return array_values(Product::query()->where('is_active', true)->orderBy('name')->pluck('name')->all());
    }

    /** Ledgers a charge can go to. @return list<string> */
    public function ledgerNames(): array
    {
        return array_values(app(ChargeLedgers::class)->all()->pluck('name')->all());
    }

    /** @return array<int, string> */
    public function units(): array
    {
        return Unit::query()->orderBy('code')->pluck('code', 'id')->all();
    }
}
