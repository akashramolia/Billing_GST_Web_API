<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Ledgers;

use App\Enums\PartyType;
use App\Filament\App\Support\LedgerResourceBase;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class LedgerResource extends LedgerResourceBase
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static string|UnitEnum|null $navigationGroup = 'Masters';

    protected static ?int $navigationSort = 4;

    protected static ?string $modelLabel = 'ledger';

    protected static ?string $slug = 'ledgers';

    public static function partyType(): ?PartyType
    {
        return null;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListLedgers::route('/'),
            'create' => Pages\CreateLedger::route('/create'),
            'edit' => Pages\EditLedger::route('/{record}/edit'),
        ];
    }
}
