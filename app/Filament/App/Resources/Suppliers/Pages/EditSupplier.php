<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Suppliers\Pages;

use App\Actions\Masters\LedgerActions;
use App\Enums\VoucherType;
use App\Filament\App\Pages\Reports;
use App\Filament\App\Resources\Suppliers\SupplierResource;
use App\Filament\App\Support\VoucherLinks;
use App\Filament\Concerns\RunsDomainActions;
use App\Filament\Support\Records;
use App\Models\Ledger;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditSupplier extends EditRecord
{
    use RunsDomainActions;

    protected static string $resource = SupplierResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return $this->domain(fn () => app(LedgerActions::class)->save($data, Records::as($record, Ledger::class), SupplierResource::partyType()));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('newVoucher')->label('New purchase')->icon('heroicon-o-plus')
                ->url(fn () => VoucherLinks::create(VoucherType::Purchase, Records::as($this->record, Ledger::class)->id)),
            Action::make('statement')->label('Statement')->icon('heroicon-o-document-text')
                ->url(fn () => Reports::getUrl(['report' => 'ledger', 'ledger_id' => Records::as($this->record, Ledger::class)->id])),
            Action::make('delete')->label('Delete')->color('danger')->icon('heroicon-o-trash')->requiresConfirmation()
                ->hidden(fn () => Records::as($this->record, Ledger::class)->is_system)
                ->action(function () {
                    $this->domain(fn () => app(LedgerActions::class)->delete(Records::as($this->record, Ledger::class)));
                    $this->redirect(SupplierResource::getUrl());
                }),
        ];
    }
}
