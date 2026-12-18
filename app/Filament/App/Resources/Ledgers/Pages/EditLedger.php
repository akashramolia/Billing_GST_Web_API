<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Ledgers\Pages;

use App\Actions\Masters\LedgerActions;
use App\Filament\App\Pages\Reports;
use App\Filament\App\Resources\Ledgers\LedgerResource;
use App\Filament\App\Support\HistoryAction;
use App\Filament\Concerns\RunsDomainActions;
use App\Filament\Support\Records;
use App\Models\Ledger;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditLedger extends EditRecord
{
    use RunsDomainActions;

    protected static string $resource = LedgerResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return $this->domain(fn () => app(LedgerActions::class)->save($data, Records::as($record, Ledger::class), LedgerResource::partyType()));
    }

    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([
                Action::make('statement')->label('Statement')->icon('heroicon-o-document-text')
                    ->url(fn () => Reports::link(['report' => 'ledger', 'ledger_id' => Records::as($this->record, Ledger::class)->id])),
                HistoryAction::make(),
                Action::make('delete')->label('Delete')->color('danger')->icon('heroicon-o-trash')->requiresConfirmation()
                    ->hidden(fn () => Records::as($this->record, Ledger::class)->is_system)
                    ->action(function () {
                        $this->domain(fn () => app(LedgerActions::class)->delete(Records::as($this->record, Ledger::class)));
                        $this->redirect(LedgerResource::getUrl());
                    }),
            ])->label('More')->icon('heroicon-m-ellipsis-vertical')->button()->color('gray'),
        ];
    }
}
