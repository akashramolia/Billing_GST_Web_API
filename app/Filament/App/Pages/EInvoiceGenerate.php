<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Actions\Gst\EInvoiceActions;
use App\Domain\Gst\Portal\EInvoiceAnswer;
use App\Domain\Gst\Portal\EInvoiceFile;
use App\Domain\Gst\Portal\PortalDocument;
use App\Filament\App\Support\LimitedPage;
use App\Filament\App\Support\PortalTablePage;
use App\Filament\Support\Records;
use App\Filament\Support\Totals;
use App\Models\Voucher;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/** Billing → E-invoice → Generate (module 28). */
class EInvoiceGenerate extends PortalTablePage
{
    use LimitedPage;

    protected static ?string $navigationParentItem = 'E-invoice';

    protected static ?string $navigationLabel = 'Generate e-invoice';

    protected static ?int $navigationSort = 1;

    protected static ?string $title = 'Generate e-invoice';

    protected static ?string $slug = 'e-invoice-generate';

    public static function roleNeeds(): string
    {
        return 'eway.create';
    }

    public static function planFeature(): string
    {
        return 'e_invoice';
    }

    public function getSubheading(): string
    {
        return '1. Tick the bills and download the file. 2. Upload it on the e-invoice portal under "Bulk upload". 3. Upload the portal\'s answer here, or enter the IRN of one bill.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('answer')->label('Upload the portal\'s answer')->icon('heroicon-o-arrow-up-tray')->modalSubmitActionLabel('Upload')
                ->modalDescription('The JSON file that the e-invoice portal gives after the upload. Each IRN and QR code is added to its bill.')
                ->schema(fn (): array => [
                    FileUpload::make('file')->label('JSON file')->required()->disk('local')->directory('tmp-uploads')
                        ->acceptedFileTypes(['application/json', 'text/plain', 'application/octet-stream', '.json'])->maxSize((int) config('billing.import_max_kb')),
                ])
                ->action(function (array $data, Action $action, EInvoiceActions $actions): void {
                    $path = (string) $data['file'];
                    $json = (string) Storage::disk('local')->get($path);
                    Storage::disk('local')->delete($path);
                    /** @var array{added: int, skipped: list<string>}|null $result */
                    $result = $this->attempt(fn (): array => $actions->import(Records::company(), $json, self::user()));
                    if ($result !== null) {
                        $n = Notification::make()->title($result['added'].' e-invoice(s) added'.($result['skipped'] !== [] ? ', '.count($result['skipped']).' left out' : ''));
                        $result['skipped'] === [] ? $n->success() : $n->warning()->body(e(implode('. ', array_slice($result['skipped'], 0, 10))))->persistent();
                        $n->send();
                    }
                }),
        ];
    }

    public function table(Table $table): Table
    {
        $file = new EInvoiceFile(Records::company());
        $columns = self::billColumns();

        return $table->modelLabel('bill')->pluralModelLabel('bills')->defaultSort('date', 'desc')
            ->query(fn () => EInvoiceActions::candidates()->with(PortalDocument::RELATIONS))
            ->columns([
                $columns['date']->summarize(Totals::count('Bills')), $columns['number'], $columns['party']->description(fn (Voucher $record): ?string => $record->billing_gstin ?: $record->party?->gstin),
                TextColumn::make('next')->label('Next step')->wrap()->extraCellAttributes(['style' => 'min-width:13rem'])
                    ->state(fn (Voucher $record): string => ($problems = $file->problems($record)) === [] ? 'Ready for the portal' : 'To correct: '.implode(', ', $problems))
                    ->color(fn (string $state): string => str_starts_with($state, 'Ready') ? 'success' : 'danger'),
                $columns['amount']->summarize(Totals::money()),
            ])
            ->filters([SelectFilter::make('voucher_type')->label('Type')->options(['sales' => 'Sales', 'credit_note' => 'Credit Note'])])
            ->emptyStateHeading('No bill is waiting for an e-invoice')->emptyStateDescription('Bills and credit notes to customers with a GSTIN show here until their IRN is entered.')
            ->recordActions([
                Action::make('irn')->label('Enter IRN')->icon('heroicon-o-check-circle')
                    ->modalHeading(fn (Voucher $record): string => 'E-invoice of '.$record->voucher_number)->modalSubmitActionLabel('Save')
                    ->schema(fn (): array => [
                        TextInput::make('irn')->label('IRN')->required()->maxLength(80)->placeholder('64 letters and digits'),
                        TextInput::make('ack_no')->label('Acknowledgement no.')->maxLength(20),
                        DateTimePicker::make('ack_at')->label('Acknowledgement date')->required()->seconds(false)->default(fn () => now()),
                        Textarea::make('signed_qr')->label('Signed QR code')->rows(3)->maxLength(5000)
                            ->helperText('The long text of the QR code from the portal\'s file. With it the QR code is printed on the bill, as the rules ask.'),
                    ])
                    ->action(fn (Voucher $record, array $data, Action $action, EInvoiceActions $actions) => $this->attempt(
                        fn () => $actions->record(Records::company(), $record, EInvoiceAnswer::make((string) $data['irn'], $data['ack_no'] ?? null, (string) $data['ack_at'], blank($data['signed_qr'] ?? null) ? null : trim((string) $data['signed_qr'])), self::user()), 'E-invoice saved', $action)),
            ])
            ->toolbarActions([
                BulkAction::make('download')->label('Download file for the portal')->icon('heroicon-o-arrow-down-tray')
                    ->action(function (Collection $records, EInvoiceActions $actions) {
                        $json = $this->attempt(fn (): string => $actions->file(Records::company(), $records->map(fn (Voucher $v): int => $v->id)->values()->all()));

                        return is_string($json) ? response()->streamDownload(fn () => print ($json), 'e-invoices-'.now()->format('Y-m-d-Hi').'.json', ['Content-Type' => 'application/json']) : null;
                    }),
            ]);
    }
}
