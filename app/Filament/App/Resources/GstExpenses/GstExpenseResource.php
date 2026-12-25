<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\GstExpenses;

use App\Enums\VoucherType;
use App\Filament\App\Support\VoucherResourceBase;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** Rent, freight, phone and other expenses with GST (module 26). */
class GstExpenseResource extends VoucherResourceBase
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static string|UnitEnum|null $navigationGroup = 'GST expenses voucher';

    protected static ?string $navigationLabel = 'GST expenses voucher';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'GST expense';

    protected static ?string $pluralModelLabel = 'GST expenses';

    protected static ?string $slug = 'gst-expenses';

    public static function type(): VoucherType
    {
        return VoucherType::GstExpense;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListGstExpenses::route('/'),
            'create' => Pages\CreateGstExpense::route('/create'),
            'edit' => Pages\EditGstExpense::route('/{record}/edit'),
        ];
    }
}
