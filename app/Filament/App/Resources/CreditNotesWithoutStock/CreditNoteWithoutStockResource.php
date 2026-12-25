<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\CreditNotesWithoutStock;

use App\Enums\VoucherType;
use App\Filament\App\Support\VoucherResourceBase;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** Credit note for a rate difference or discount: no products, no stock (menu: Accounting voucher → Journals). */
class CreditNoteWithoutStockResource extends VoucherResourceBase
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptRefund;

    protected static string|UnitEnum|null $navigationGroup = 'Accounting voucher';

    protected static ?string $navigationParentItem = 'Journals';

    protected static ?string $navigationLabel = 'Credit note without stock';

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'credit note without stock';

    protected static ?string $pluralModelLabel = 'credit notes without stock';

    protected static ?string $slug = 'credit-notes-without-stock';

    public static function noteType(): ?string
    {
        return 'financial';
    }

    public static function type(): VoucherType
    {
        return VoucherType::CreditNote;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCreditNotesWithoutStock::route('/'),
            'create' => Pages\CreateCreditNoteWithoutStock::route('/create'),
            'edit' => Pages\EditCreditNoteWithoutStock::route('/{record}/edit'),
        ];
    }
}
