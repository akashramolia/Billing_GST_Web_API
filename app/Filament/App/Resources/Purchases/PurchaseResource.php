<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Purchases;

use App\Enums\VoucherType;
use App\Filament\App\Support\VoucherResourceBase;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class PurchaseResource extends VoucherResourceBase
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingCart;

    protected static string|UnitEnum|null $navigationGroup = 'Billing';

    protected static ?string $navigationParentItem = 'Purchase';

    protected static ?string $navigationLabel = 'Purchase invoice';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'purchase';

    protected static ?string $slug = 'purchases';

    public static function type(): VoucherType
    {
        return VoucherType::Purchase;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPurchases::route('/'),
            'create' => Pages\CreatePurchase::route('/create'),
            'edit' => Pages\EditPurchase::route('/{record}/edit'),
        ];
    }
}
