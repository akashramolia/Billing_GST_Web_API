<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\DebitNotesWithoutStock;

use App\Enums\VoucherType;
use App\Filament\App\Support\VoucherResourceBase;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** Debit note for a rate difference or discount: no products, no stock (menu: Accounting voucher → Journals). */
class DebitNoteWithoutStockResource extends VoucherResourceBase
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUturnLeft;

    protected static string|UnitEnum|null $navigationGroup = 'Accounting voucher';

    protected static ?string $navigationParentItem = 'Journals';

    protected static ?string $navigationLabel = 'Debit note without stock';

    protected static ?int $navigationSort = 3;

    protected static ?string $modelLabel = 'debit note without stock';

    protected static ?string $pluralModelLabel = 'debit notes without stock';

    protected static ?string $slug = 'debit-notes-without-stock';

    public static function noteType(): ?string
    {
        return 'financial';
    }

    public static function type(): VoucherType
    {
        return VoucherType::DebitNote;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDebitNotesWithoutStock::route('/'),
            'create' => Pages\CreateDebitNoteWithoutStock::route('/create'),
            'edit' => Pages\EditDebitNoteWithoutStock::route('/{record}/edit'),
        ];
    }
}
