<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Clients;

use App\Enums\PartyType;
use App\Filament\App\Support\LedgerResourceBase;
use App\Filament\App\Support\RelationManagers\OutstandingBillsRelationManager;
use App\Filament\App\Support\RelationManagers\PartyHistoryRelationManager;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class ClientResource extends LedgerResourceBase
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|UnitEnum|null $navigationGroup = 'Masters';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'client';

    protected static ?string $slug = 'clients';

    public static function partyType(): ?PartyType
    {
        return PartyType::Customer;
    }

    public static function getRelations(): array
    {
        return [PartyHistoryRelationManager::class, OutstandingBillsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListClients::route('/'),
            'create' => Pages\CreateClient::route('/create'),
            'edit' => Pages\EditClient::route('/{record}/edit'),
        ];
    }
}
