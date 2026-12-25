<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Receipts;

use App\Enums\VoucherType;
use App\Filament\App\Support\VoucherResourceBase;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class ReceiptResource extends VoucherResourceBase
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static string|UnitEnum|null $navigationGroup = 'Accounting voucher';

    protected static ?string $navigationLabel = 'Receipt voucher';

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'receipt';

    protected static ?string $slug = 'receipts';

    public static function type(): VoucherType
    {
        return VoucherType::Receipt;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListReceipts::route('/'),
            'create' => Pages\CreateReceipt::route('/create'),
            'edit' => Pages\EditReceipt::route('/{record}/edit'),
        ];
    }
}
