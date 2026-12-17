<?php

declare(strict_types=1);

namespace App\Filament\App\Support\RelationManagers;

use App\Enums\VoucherType;
use App\Filament\App\Support\VoucherLinks;
use App\Filament\Support\Totals;
use App\Models\Voucher;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/** Client/supplier History tab: the party's invoices, purchases, receipts and payments (app: party History). */
class PartyHistoryRelationManager extends RelationManager
{
    protected static string $relationship = 'partyVouchers';

    protected static ?string $title = 'History';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table->recordTitleAttribute('voucher_number')
            ->defaultSort('date', 'desc')
            ->columns([
                TextColumn::make('date')->date('d-m-Y')->sortable(),
                TextColumn::make('voucher_type')->label('Type')->formatStateUsing(fn (VoucherType $state) => $state->label()),
                TextColumn::make('voucher_number')->label('Number')->searchable()->summarize(Totals::count('Vouchers')),
                TextColumn::make('grand_total')->label('Amount')->money('INR')->alignEnd()->summarize(Totals::money('Total (posted)')->query(fn ($query) => $query->where('status', 'posted'))),
                TextColumn::make('status')->badge()->color(fn (Voucher $record) => $record->isCancelled() ? 'danger' : 'success')
                    ->state(fn (Voucher $record) => $record->isCancelled() ? 'Cancelled' : 'Posted'),
            ])
            ->filters([
                SelectFilter::make('voucher_type')->label('Type')->options(collect(VoucherType::cases())->mapWithKeys(fn (VoucherType $t) => [$t->value => $t->label()])->all()),
            ])
            ->recordUrl(fn (Voucher $record) => VoucherLinks::edit($record));
    }
}
