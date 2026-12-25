<?php

declare(strict_types=1);

namespace App\Filament\App\Support;

use App\Domain\Access\Permissions;
use App\Domain\Accounting\LedgerBalances;
use App\Enums\PartyType;
use App\Filament\Support\Totals;
use App\Models\Ledger;
use App\Support\Money;
use Filament\Actions\EditAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Shared resource for clients, suppliers and other ledgers (all are rows in `ledgers`). */
abstract class LedgerResourceBase extends Resource
{
    use LimitedResource;

    protected static ?string $model = Ledger::class;

    protected static ?string $recordTitleAttribute = 'name';

    public static function roleArea(): string
    {
        return Permissions::partyArea(static::partyType());
    }

    abstract public static function partyType(): ?PartyType;

    public static function getEloquentQuery(): Builder
    {
        $type = static::partyType();

        return parent::getEloquentQuery()
            ->when($type, fn ($q) => $q->where('party_type', $type->value))
            ->when($type === null, fn ($q) => $q->whereNull('party_type'));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components(LedgerForm::components(static::partyType() !== null));
    }

    public static function table(Table $table): Table
    {
        $party = static::partyType() !== null;

        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('group.name')->label('Group')->visible(! $party)->sortable(),
                TextColumn::make('gstin')->label('GSTIN')->searchable()->visible($party),
                TextColumn::make('mobile')->searchable()->visible($party),
                TextColumn::make('city')->searchable()->toggleable()->summarize(Totals::count('Ledgers')),
                TextColumn::make('balance')->label('Balance')->alignEnd()
                    ->state(function (Ledger $record): string {
                        $b = app(LedgerBalances::class)->balance($record);

                        return Money::format($b->abs()).' '.($b->isNegative() ? 'Cr' : 'Dr');
                    })->summarize(Totals::ledgerBalances()),
                IconColumn::make('is_active')->label('Active')->boolean()->toggleable(),
            ])
            ->filters([
                SelectFilter::make('group_id')->label('Group')->relationship('group', 'name')->searchable()->preload()->visible(! $party),
                TernaryFilter::make('is_active')->label('Active'),
            ])
            ->recordActions([EditAction::make()->label(fn (): string => static::may('edit') ? 'Edit' : 'View')->authorize(fn (): bool => static::may('view'))]);
    }
}
