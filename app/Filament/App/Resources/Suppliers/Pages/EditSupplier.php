<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Suppliers\Pages;

use App\Actions\Masters\LedgerActions;
use App\Domain\Access\Access;
use App\Enums\VoucherType;
use App\Filament\App\Pages\Reports;
use App\Filament\App\Resources\Suppliers\SupplierResource;
use App\Filament\App\Support\HistoryAction;
use App\Filament\App\Support\ReadOnlyWithoutEdit;
use App\Filament\App\Support\VoucherLinks;
use App\Filament\Concerns\RunsDomainActions;
use App\Filament\Support\Records;
use App\Models\Ledger;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditSupplier extends EditRecord
{
    use ReadOnlyWithoutEdit;
    use RunsDomainActions;

    protected static string $resource = SupplierResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return $this->domain(fn () => app(LedgerActions::class)->save($data, Records::as($record, Ledger::class), SupplierResource::partyType()));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('newVoucher')->label('New purchase')->icon('heroicon-o-plus')->visible(fn (): bool => Access::can('purchases.create'))
                ->url(fn () => VoucherLinks::create(VoucherType::Purchase, Records::as($this->record, Ledger::class)->id)),
            ActionGroup::make([
                Action::make('purchases')->label('Purchases')->icon('heroicon-o-shopping-cart')->visible(fn (): bool => Access::can('purchase_reports.view'))
                    ->url(fn () => Reports::link(['report' => 'purchase-register', 'party_id' => Records::as($this->record, Ledger::class)->id, 'group_by' => 'none'])),
                Action::make('statement')->label('Statement')->icon('heroicon-o-document-text')->visible(fn (): bool => Access::can('books.view'))
                    ->url(fn () => Reports::link(['report' => 'ledger', 'ledger_id' => Records::as($this->record, Ledger::class)->id])),
                HistoryAction::make(),
                Action::make('delete')->label('Delete')->color('danger')->icon('heroicon-o-trash')->requiresConfirmation()
                    ->visible(fn (): bool => SupplierResource::may('delete') && ! Records::as($this->record, Ledger::class)->is_system)
                    ->action(function () {
                        $this->domain(fn () => app(LedgerActions::class)->delete(Records::as($this->record, Ledger::class)));
                        $this->redirect(SupplierResource::getUrl());
                    }),
            ])->label('More')->icon('heroicon-m-ellipsis-vertical')->button()->color('gray'),
        ];
    }
}
