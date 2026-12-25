<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Actions\Gst\EwayBillActions;
use App\Domain\Gst\Portal\EwayBillFile;
use App\Domain\Gst\Portal\PortalDocument;
use App\Enums\VoucherType;
use App\Filament\App\Support\DateInput;
use App\Filament\App\Support\LimitedPage;
use App\Filament\App\Support\PortalTablePage;
use App\Filament\Support\Records;
use App\Filament\Support\Totals;
use App\Models\EwayBill;
use App\Models\Voucher;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Billing → E-way bill → Generate (module 28). */
class EwayBillGenerate extends PortalTablePage
{
    use LimitedPage;

    protected static ?string $navigationParentItem = 'E-way bill';

    protected static ?string $navigationLabel = 'Generate e-way bill';

    protected static ?int $navigationSort = 1;

    protected static ?string $title = 'Generate e-way bill';

    protected static ?string $slug = 'eway-bill-generate';

    public static function roleNeeds(): string
    {
        return 'eway.create';
    }

    public static function planFeature(): string
    {
        return 'eway_bill';
    }

    public function getSubheading(): string
    {
        return '1. Add the transport details. 2. Tick the bills and download the file. 3. Upload it on ewaybillgst.gov.in under "Generate bulk". 4. Enter the number you get.';
    }

    public function table(Table $table): Table
    {
        $file = new EwayBillFile(Records::company());
        $limit = (string) config('billing.eway_bill_above');
        $columns = self::billColumns();

        return $table->modelLabel('bill')->pluralModelLabel('bills')->defaultSort('date', 'desc')
            ->query(fn () => EwayBillActions::candidates()->with([...PortalDocument::RELATIONS, 'ewayBill']))
            ->columns([
                $columns['date']->summarize(Totals::count('Bills')), $columns['number'], $columns['party'],
                TextColumn::make('next')->label('Next step')->wrap()->description(fn (Voucher $record): ?string => self::transport($record->ewayBill))->extraCellAttributes(['style' => 'min-width:11rem'])->state(function (Voucher $record) use ($file): string {
                    $problems = $file->problems($record);

                    return match (true) {
                        $problems !== [] => 'To correct: '.implode(', ', $problems),
                        $record->ewayBill === null => 'Add transport details',
                        default => 'Ready for the portal',
                    };
                })->color(fn (string $state): string => match (true) {
                    str_starts_with($state, 'Ready') => 'success', str_starts_with($state, 'To correct') => 'danger', default => 'gray',
                }),
                $columns['amount']->summarize(Totals::money()),
            ])
            ->filters([
                Filter::make('above')->label('Only above ₹ '.number_format((int) $limit))->default()->query(fn (Builder $query) => $query->where('grand_total', '>', $limit)),
                SelectFilter::make('voucher_type')->label('Type')->options(collect(EwayBillFile::TYPES)->mapWithKeys(fn (VoucherType $t): array => [$t->value => $t->label()])->all()),
            ])
            ->emptyStateHeading('No bill needs an e-way bill')->emptyStateDescription('Bills with goods show here until their e-way bill number is entered. Remove the filter to see smaller bills too.')
            ->recordActions([$this->detailsAction(), $this->numberAction()])
            ->toolbarActions([
                BulkAction::make('download')->label('Download file for the portal')->icon('heroicon-o-arrow-down-tray')
                    ->action(function (Collection $records, EwayBillActions $actions) {
                        $json = $this->attempt(fn (): string => $actions->file(Records::company(), $records->map(fn (Voucher $v): int => $v->id)->values()->all()));

                        return is_string($json) ? response()->streamDownload(fn () => print ($json), 'eway-bills-'.now()->format('Y-m-d-Hi').'.json', ['Content-Type' => 'application/json']) : null;
                    }),
            ]);
    }

    private static function transport(?EwayBill $e): ?string
    {
        return $e === null ? null : implode(' · ', array_filter([EwayBill::MODES[$e->transport_mode], $e->vehicle_no ?? $e->transport_doc_no ?? $e->transporter_name ?? $e->transporter_id, $e->distance_km.' km']));
    }

    private function detailsAction(): Action
    {
        $road = fn (Get $get): bool => (int) $get('transport_mode') === 1;

        return Action::make('details')->label('Transport')->icon('heroicon-o-truck')
            ->modalHeading(fn (Voucher $record): string => 'Transport details of '.$record->voucher_number)->modalSubmitActionLabel('Save')
            ->fillForm(fn (Voucher $record): array => $record->ewayBill?->only(['transport_mode', 'distance_km', 'transporter_id', 'transporter_name', 'transport_doc_no', 'transport_doc_date', 'vehicle_no', 'vehicle_type', 'sub_type', 'sub_type_text'])
                ?? ['transport_mode' => 1, 'vehicle_type' => 'R', 'sub_type' => 8, 'sub_type_text' => 'Delivery challan'])
            ->schema(fn (Voucher $record): array => [
                Grid::make(2)->schema([
                    Select::make('sub_type')->label('Reason for the movement')->options(EwayBill::CHALLAN_TYPES)->required()->live()
                        ->visible($record->voucher_type === VoucherType::DeliveryChallan),
                    TextInput::make('sub_type_text')->label('Reason in words')->maxLength(20)
                        ->visible(fn (Get $get): bool => $record->voucher_type === VoucherType::DeliveryChallan && (int) $get('sub_type') === 8),
                    Select::make('transport_mode')->label('Transport by')->options(EwayBill::MODES)->required()->live(),
                    TextInput::make('distance_km')->label('Distance (km)')->required()->integer()->minValue(0)->maxValue(4000)->helperText('Enter 0 to let the portal work it out from the PIN codes.'),
                    TextInput::make('vehicle_no')->label('Vehicle number')->maxLength(20)->placeholder('GJ05AB1234')->visible($road),
                    Select::make('vehicle_type')->label('Vehicle type')->options(EwayBill::VEHICLE_TYPES)->visible($road),
                    TextInput::make('transporter_name')->label('Transporter name')->maxLength(100),
                    TextInput::make('transporter_id')->label('Transporter ID')->maxLength(20)->helperText('GSTIN or TRANSIN, 15 letters and digits.'),
                    TextInput::make('transport_doc_no')->label('Transport document no.')->maxLength(15)->helperText('LR, RR or airway bill number.'),
                    DateInput::make('transport_doc_date')->label('Transport document date'),
                ]),
            ])
            ->action(fn (Voucher $record, array $data, Action $action, EwayBillActions $actions) => $this->attempt(fn () => $actions->saveDetails(Records::company(), $record, $data, self::user()), 'Transport details saved', $action));
    }

    private function numberAction(): Action
    {
        return Action::make('number')->label('Enter number')->icon('heroicon-o-check-circle')->visible(fn (Voucher $record): bool => $record->ewayBill !== null)
            ->modalHeading(fn (Voucher $record): string => 'E-way bill number of '.$record->voucher_number)->modalSubmitActionLabel('Save')
            ->schema(fn (Voucher $record): array => [
                TextInput::make('number')->label('E-way bill number')->required()->maxLength(20)->placeholder('12 digits'),
                DateTimePicker::make('generated_at')->label('Made on')->required()->seconds(false)->default(fn () => now()),
                DateTimePicker::make('valid_until')->label('Valid until')->required()->seconds(false)
                    ->default(fn () => EwayBillActions::validUntil(CarbonImmutable::now(), (int) $record->ewayBill?->distance_km, $record->ewayBill->vehicle_type ?? 'R'))
                    ->helperText('Worked out from the distance. Change it if the portal shows another time.'),
            ])
            ->action(fn (Voucher $record, array $data, Action $action, EwayBillActions $actions) => $this->attempt(
                fn () => $record->ewayBill === null ? null : $actions->recordNumber($record->ewayBill, (string) $data['number'], (string) $data['generated_at'], (string) $data['valid_until']), 'E-way bill number saved', $action));
    }
}
