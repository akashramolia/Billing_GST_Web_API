<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Clients\Pages;

use App\Actions\Masters\LedgerActions;
use App\Domain\Access\Access;
use App\Enums\VoucherType;
use App\Filament\App\Pages\Reports;
use App\Filament\App\Resources\Clients\ClientResource;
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

class EditClient extends EditRecord
{
    use ReadOnlyWithoutEdit;
    use RunsDomainActions;

    protected static string $resource = ClientResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return $this->domain(fn () => app(LedgerActions::class)->save($data, Records::as($record, Ledger::class), ClientResource::partyType()));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('newVoucher')->label('New sales invoice')->icon('heroicon-o-plus')->visible(fn (): bool => Access::can('sales.create'))
                ->url(fn () => VoucherLinks::create(VoucherType::Sales, Records::as($this->record, Ledger::class)->id)),
            ActionGroup::make([
                Action::make('sales')->label('Sales invoices')->icon('heroicon-o-receipt-percent')->visible(fn (): bool => Access::can('sales_reports.view'))
                    ->url(fn () => Reports::link(['report' => 'sales-register', 'party_id' => Records::as($this->record, Ledger::class)->id, 'group_by' => 'none'])),
                Action::make('statement')->label('Statement')->icon('heroicon-o-document-text')->visible(fn (): bool => Access::can('books.view'))
                    ->url(fn () => Reports::link(['report' => 'ledger', 'ledger_id' => Records::as($this->record, Ledger::class)->id])),
                HistoryAction::make(),
                Action::make('delete')->label('Delete')->color('danger')->icon('heroicon-o-trash')->requiresConfirmation()
                    ->visible(fn (): bool => ClientResource::may('delete') && ! Records::as($this->record, Ledger::class)->is_system)
                    ->action(function () {
                        $this->domain(fn () => app(LedgerActions::class)->delete(Records::as($this->record, Ledger::class)));
                        $this->redirect(ClientResource::getUrl());
                    }),
            ])->label('More')->icon('heroicon-m-ellipsis-vertical')->button()->color('gray'),
        ];
    }
}
