<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\DebitNotes;

use App\Enums\VoucherType;
use App\Filament\App\Support\VoucherResourceBase;
use BackedEnum;
use Filament\Support\Icons\Heroicon;

class DebitNoteResource extends VoucherResourceBase
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUturnLeft;

    protected static ?string $navigationLabel = 'Debit note with stock';

    protected static ?string $modelLabel = 'debit note with stock';

    protected static ?string $pluralModelLabel = 'debit notes with stock';

    protected static ?string $slug = 'debit-notes';

    public static function noteType(): ?string
    {
        return 'item';
    }

    public static function type(): VoucherType
    {
        return VoucherType::DebitNote;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDebitNotes::route('/'),
            'create' => Pages\CreateDebitNote::route('/create'),
            'edit' => Pages\EditDebitNote::route('/{record}/edit'),
        ];
    }
}
