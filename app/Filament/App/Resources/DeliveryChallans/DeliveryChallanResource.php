<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\DeliveryChallans;

use App\Enums\VoucherType;
use App\Filament\App\Support\VoucherResourceBase;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** Goods sent before the bill: they leave stock now, the accounts change when it is billed (module 26). */
class DeliveryChallanResource extends VoucherResourceBase
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static string|UnitEnum|null $navigationGroup = 'Billing';

    protected static ?string $navigationParentItem = 'Sales';

    protected static ?string $navigationLabel = 'Delivery challan';

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'delivery challan';

    protected static ?string $pluralModelLabel = 'delivery challans';

    protected static ?string $slug = 'delivery-challans';

    public static function type(): VoucherType
    {
        return VoucherType::DeliveryChallan;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDeliveryChallans::route('/'),
            'create' => Pages\CreateDeliveryChallan::route('/create'),
            'edit' => Pages\EditDeliveryChallan::route('/{record}/edit'),
        ];
    }
}
