<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\FixedAssets;

use App\Enums\VoucherType;
use App\Filament\App\Support\VoucherResourceBase;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** Furniture, computers, machines and other assets bought with GST (module 26). */
class FixedAssetResource extends VoucherResourceBase
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static string|UnitEnum|null $navigationGroup = 'GST expenses voucher';

    protected static ?string $navigationLabel = 'Fixed asset GST voucher';

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'fixed asset voucher';

    protected static ?string $pluralModelLabel = 'fixed asset vouchers';

    protected static ?string $slug = 'fixed-assets';

    public static function type(): VoucherType
    {
        return VoucherType::AssetPurchase;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListFixedAssets::route('/'),
            'create' => Pages\CreateFixedAsset::route('/create'),
            'edit' => Pages\EditFixedAsset::route('/{record}/edit'),
        ];
    }
}
