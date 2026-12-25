<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\PurchaseChallans;

use App\Enums\VoucherType;
use App\Filament\App\Support\VoucherResourceBase;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** Goods received before the supplier's bill: they come into stock now (module 26). */
class PurchaseChallanResource extends VoucherResourceBase
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static string|UnitEnum|null $navigationGroup = 'Billing';

    protected static ?string $navigationParentItem = 'Purchase';

    protected static ?string $navigationLabel = 'Purchase challan';

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'purchase challan';

    protected static ?string $pluralModelLabel = 'purchase challans';

    protected static ?string $slug = 'purchase-challans';

    public static function type(): VoucherType
    {
        return VoucherType::PurchaseChallan;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPurchaseChallans::route('/'),
            'create' => Pages\CreatePurchaseChallan::route('/create'),
            'edit' => Pages\EditPurchaseChallan::route('/{record}/edit'),
        ];
    }
}
