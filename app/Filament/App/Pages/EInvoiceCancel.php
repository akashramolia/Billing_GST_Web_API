<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Actions\Gst\EInvoiceActions;
use App\Filament\App\Support\LimitedPage;
use App\Filament\App\Support\PortalTablePage;
use App\Filament\Support\Totals;
use App\Models\EInvoice;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Billing → E-invoice → Cancel (module 28). */
class EInvoiceCancel extends PortalTablePage
{
    use LimitedPage;

    protected static ?string $navigationParentItem = 'E-invoice';

    protected static ?string $navigationLabel = 'Cancel e-invoice';

    protected static ?int $navigationSort = 2;

    protected static ?string $title = 'Cancel e-invoice';

    protected static ?string $slug = 'e-invoice-cancel';

    public static function roleNeeds(): string
    {
        return 'eway.delete';
    }

    public static function planFeature(): string
    {
        return 'e_invoice';
    }

    public function table(Table $table): Table
    {
        $columns = self::billColumns('voucher.');

        return $table->modelLabel('e-invoice')->pluralModelLabel('e-invoices')->defaultSort('ack_at', 'desc')
            ->query(fn () => EInvoice::query()->where('status', EInvoice::ACTIVE)->with('voucher.party'))
            ->columns([
                $columns['number']->summarize(Totals::count('E-invoices')), $columns['date'], $columns['party'],
                TextColumn::make('irn')->label('IRN')->searchable()->limit(24)->tooltip(fn (EInvoice $record): string => $record->irn)->copyable(),
                TextColumn::make('ack_at')->label('Acknowledged on')->dateTime('d-m-Y H:i')->sortable(),
                $columns['amount']->summarize(Totals::money()),
            ])
            ->emptyStateHeading('No active e-invoices')->emptyStateDescription('An e-invoice shows here once its IRN is entered on the Generate page.')
            ->recordActions([
                $this->cancelAction('e-invoice', fn (EInvoice $record, int $reason, ?string $note, string $at) => app(EInvoiceActions::class)->cancel($record, $reason, $note, $at)),
            ]);
    }
}
