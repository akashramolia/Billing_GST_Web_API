<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Suppliers;

use App\Enums\PartyType;
use App\Filament\App\Support\LedgerResourceBase;
use App\Filament\App\Support\RelationManagers\OutstandingBillsRelationManager;
use App\Filament\App\Support\RelationManagers\PartyHistoryRelationManager;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class SupplierResource extends LedgerResourceBase
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static string|UnitEnum|null $navigationGroup = 'Masters';

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'supplier';

    protected static ?string $slug = 'suppliers';

    public static function partyType(): ?PartyType
    {
        return PartyType::Supplier;
    }

    public static function getRelations(): array
    {
        return [PartyHistoryRelationManager::class, OutstandingBillsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSuppliers::route('/'),
            'create' => Pages\CreateSupplier::route('/create'),
            'edit' => Pages\EditSupplier::route('/{record}/edit'),
        ];
    }
}
