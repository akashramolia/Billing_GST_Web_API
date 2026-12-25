<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\CreditNotes;

use App\Enums\VoucherType;
use App\Filament\App\Support\VoucherResourceBase;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class CreditNoteResource extends VoucherResourceBase
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptRefund;

    protected static string|UnitEnum|null $navigationGroup = 'Billing';

    protected static ?string $navigationParentItem = 'Credit / debit note';

    protected static ?string $navigationLabel = 'Credit note with stock';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'credit note with stock';

    protected static ?string $pluralModelLabel = 'credit notes with stock';

    protected static ?string $slug = 'credit-notes';

    public static function noteType(): ?string
    {
        return 'item';
    }

    public static function type(): VoucherType
    {
        return VoucherType::CreditNote;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCreditNotes::route('/'),
            'create' => Pages\CreateCreditNote::route('/create'),
            'edit' => Pages\EditCreditNote::route('/{record}/edit'),
        ];
    }
}
