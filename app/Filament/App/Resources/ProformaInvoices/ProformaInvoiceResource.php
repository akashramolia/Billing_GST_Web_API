<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\ProformaInvoices;

use App\Enums\VoucherType;
use App\Filament\App\Support\VoucherResourceBase;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** Quotation in the shape of an invoice: no stock, no accounts (module 26). */
class ProformaInvoiceResource extends VoucherResourceBase
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentMagnifyingGlass;

    protected static string|UnitEnum|null $navigationGroup = 'Billing';

    protected static ?string $navigationParentItem = 'Sales';

    protected static ?string $navigationLabel = 'Proforma invoice';

    protected static ?int $navigationSort = 3;

    protected static ?string $modelLabel = 'proforma invoice';

    protected static ?string $pluralModelLabel = 'proforma invoices';

    protected static ?string $slug = 'proforma-invoices';

    public static function type(): VoucherType
    {
        return VoucherType::Proforma;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListProformaInvoices::route('/'),
            'create' => Pages\CreateProformaInvoice::route('/create'),
            'edit' => Pages\EditProformaInvoice::route('/{record}/edit'),
        ];
    }
}
