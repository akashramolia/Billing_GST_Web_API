<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\StockVouchers;

use App\Enums\VoucherType;
use App\Filament\App\Support\VoucherResourceBase;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** Stock in or out without a bill: damage, samples, own use, production (module 26). */
class StockVoucherResource extends VoucherResourceBase
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static string|UnitEnum|null $navigationGroup = 'Billing';

    protected static ?string $navigationLabel = 'Stock voucher';

    protected static ?int $navigationSort = 4;

    protected static ?string $modelLabel = 'stock voucher';

    protected static ?string $pluralModelLabel = 'stock vouchers';

    protected static ?string $slug = 'stock-vouchers';

    public static function type(): VoucherType
    {
        return VoucherType::StockJournal;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListStockVouchers::route('/'),
            'create' => Pages\CreateStockVoucher::route('/create'),
            'edit' => Pages\EditStockVoucher::route('/{record}/edit'),
        ];
    }
}
