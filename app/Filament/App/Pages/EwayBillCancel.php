<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Actions\Gst\EwayBillActions;
use App\Filament\App\Support\LimitedPage;
use App\Filament\App\Support\PortalTablePage;
use App\Filament\Support\Totals;
use App\Models\EwayBill;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Billing → E-way bill → Cancel (module 28). */
class EwayBillCancel extends PortalTablePage
{
    use LimitedPage;

    protected static ?string $navigationParentItem = 'E-way bill';

    protected static ?string $navigationLabel = 'Cancel e-way bill';

    protected static ?int $navigationSort = 2;

    protected static ?string $title = 'Cancel e-way bill';

    protected static ?string $slug = 'eway-bill-cancel';

    public static function roleNeeds(): string
    {
        return 'eway.delete';
    }

    public static function planFeature(): string
    {
        return 'eway_bill';
    }

    public function table(Table $table): Table
    {
        return self::activeBills($table)->recordActions([
            $this->cancelAction('e-way bill', fn (EwayBill $record, int $reason, ?string $note, string $at) => app(EwayBillActions::class)->cancel($record, $reason, $note, $at)),
        ]);
    }

    /** Active e-way bills, newest first; also used by the print page. */
    public static function activeBills(Table $table): Table
    {
        $columns = self::billColumns('voucher.');

        return $table->modelLabel('e-way bill')->pluralModelLabel('e-way bills')->defaultSort('generated_at', 'desc')
            ->query(fn () => EwayBill::query()->where('status', EwayBill::ACTIVE)->with('voucher.party'))
            ->columns([
                TextColumn::make('number')->label('E-way bill no.')->searchable()->weight('bold')->summarize(Totals::count('E-way bills')),
                TextColumn::make('generated_at')->label('Made on')->dateTime('d-m-Y H:i')->sortable(),
                TextColumn::make('valid_until')->label('Valid until')->dateTime('d-m-Y H:i')->sortable()
                    ->color(fn (EwayBill $record): ?string => $record->valid_until?->isPast() ? 'danger' : null),
                $columns['number'], $columns['party'],
                $columns['amount']->summarize(Totals::money()),
            ])
            ->emptyStateHeading('No active e-way bills')->emptyStateDescription('An e-way bill shows here once its number is entered on the Generate page.');
    }
}
