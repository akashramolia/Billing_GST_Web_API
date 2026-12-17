<?php

declare(strict_types=1);

namespace App\Filament\App\Support\RelationManagers;

use App\Domain\Accounting\PostingEngine;
use App\Enums\BillRefType;
use App\Filament\App\Support\VoucherLinks;
use App\Filament\Support\Totals;
use App\Models\BillReference;
use App\Support\Money;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Client/supplier Outstanding tab: bills not yet fully received or paid (app: party Outstanding; API /outstanding). */
class OutstandingBillsRelationManager extends RelationManager
{
    protected static string $relationship = 'billReferences';

    protected static ?string $title = 'Outstanding bills';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        $posting = app(PostingEngine::class);

        return $table->recordTitleAttribute('bill_no')
            ->modifyQueryUsing(fn (Builder $query) => $query->where('ref_type', BillRefType::New->value)
                ->whereRaw('amount > (select coalesce(sum(a.amount), 0) from bill_references a where a.against_id = bill_references.id)')
                ->with('voucher'))
            ->defaultSort('bill_date')
            ->emptyStateHeading('No pending bills')
            ->columns([
                TextColumn::make('bill_no')->label('Bill no.')->searchable(),
                TextColumn::make('bill_date')->label('Date')->date('d-m-Y')->sortable()->summarize(Totals::count('Bills')),
                TextColumn::make('due_date')->label('Due')->date('d-m-Y')->placeholder('—')->sortable(),
                TextColumn::make('amount')->label('Bill amount')->money('INR')->alignEnd()->summarize(Totals::money()),
                TextColumn::make('pending')->label('Pending')->alignEnd()->weight('bold')
                    ->state(fn (BillReference $record) => Money::format($posting->outstanding($record), symbol: true))
                    ->summarize(Totals::using(fn ($query) => '₹ '.Money::format(Money::sum(BillReference::query()->whereIn('id', $query->pluck('id'))->get()->map(fn (BillReference $b) => $posting->outstanding($b)))), 'Total pending')),
                TextColumn::make('overdue')->label('Overdue')->placeholder('—')
                    ->state(fn (BillReference $record) => $record->due_date !== null && $record->due_date->isPast()
                        ? (int) $record->due_date->diffInDays(now()).' days' : null),
            ])
            ->recordUrl(fn (BillReference $record) => $record->voucher ? VoucherLinks::edit($record->voucher) : null);
    }
}
