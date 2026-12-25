<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Journals;

use App\Enums\VoucherType;
use App\Filament\App\Support\VoucherResourceBase;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class JournalResource extends VoucherResourceBase
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static string|UnitEnum|null $navigationGroup = 'Accounting voucher';

    protected static ?string $navigationParentItem = 'Journals';

    protected static ?string $navigationLabel = 'Journal voucher';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'journal';

    protected static ?string $slug = 'journals';

    public static function type(): VoucherType
    {
        return VoucherType::Journal;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListJournals::route('/'),
            'create' => Pages\CreateJournal::route('/create'),
            'edit' => Pages\EditJournal::route('/{record}/edit'),
        ];
    }
}
