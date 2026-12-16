<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Suppliers\Pages;

use App\Actions\Masters\LedgerActions;
use App\Filament\App\Pages\Reports;
use App\Filament\App\Resources\Suppliers\SupplierResource;
use App\Filament\Concerns\RunsDomainActions;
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
        /** @var Ledger $record */
        return $this->domain(fn () => app(LedgerActions::class)->save($data, $record, SupplierResource::partyType()));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('statement')->label('Statement')->icon('heroicon-o-document-text')
                ->url(fn () => Reports::getUrl(['report' => 'ledger', 'ledger_id' => $this->record->id])),
            Action::make('delete')->label('Delete')->color('danger')->icon('heroicon-o-trash')->requiresConfirmation()
                ->hidden(fn () => $this->record->is_system)
                ->action(function () {
                    $this->domain(fn () => app(LedgerActions::class)->delete($this->record));
                    $this->redirect(SupplierResource::getUrl());
                }),
        ];
    }
}
