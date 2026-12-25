<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\SalesInvoices;

use App\Enums\VoucherType;
use App\Filament\App\Support\VoucherResourceBase;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class SalesInvoiceResource extends VoucherResourceBase
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|UnitEnum|null $navigationGroup = 'Billing';

    protected static ?string $navigationParentItem = 'Sales';

    protected static ?string $navigationLabel = 'Sales invoice';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'sales invoice';

    protected static ?string $slug = 'sales-invoices';

    public static function type(): VoucherType
    {
        return VoucherType::Sales;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSalesInvoices::route('/'),
            'create' => Pages\CreateSalesInvoice::route('/create'),
            'edit' => Pages\EditSalesInvoice::route('/{record}/edit'),
        ];
    }
}
