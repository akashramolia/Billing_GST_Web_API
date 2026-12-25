<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Filament\App\Support\LimitedPage;
use App\Filament\App\Support\PortalTablePage;
use App\Filament\Support\Records;
use App\Models\EwayBill;
use App\Pdf\EwayBillPdf;
use Filament\Actions\Action;
use Filament\Tables\Table;

/** Billing → E-way bill → Print (module 28). */
class EwayBillPrint extends PortalTablePage
{
    use LimitedPage;

    protected static ?string $navigationParentItem = 'E-way bill';

    protected static ?string $navigationLabel = 'Print e-way bill';

    protected static ?int $navigationSort = 90;

    protected static ?string $title = 'Print e-way bill';

    protected static ?string $slug = 'eway-bill-print';

    public static function roleNeeds(): string
    {
        return 'eway.view';
    }

    public static function planFeature(): string
    {
        return 'eway_bill';
    }

    public function table(Table $table): Table
    {
        return EwayBillCancel::activeBills($table)->recordActions([
            Action::make('print')->label('Print')->icon('heroicon-o-printer')
                ->action(fn (EwayBill $record, EwayBillPdf $pdf) => response()->streamDownload(fn () => print ($pdf->render(Records::company(), $record)->output()), 'eway-bill-'.$record->number.'.pdf')),
        ]);
    }
}
