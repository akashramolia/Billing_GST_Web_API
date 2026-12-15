<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Groups\Pages;

use App\Actions\Masters\GroupActions;
use App\Filament\App\Resources\Groups\GroupResource;
use App\Filament\Concerns\RunsDomainActions;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditGroup extends EditRecord
{
    use RunsDomainActions;

    protected static string $resource = GroupResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $data['parent_id'] ??= $record->is_system ? $record->parent_id : null;

        return $this->domain(fn () => app(GroupActions::class)->save($data, $record));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('delete')->color('danger')->icon('heroicon-o-trash')->requiresConfirmation()
                ->hidden(fn () => $this->record->is_system)
                ->action(function () {
                    $this->domain(fn () => app(GroupActions::class)->delete($this->record));
                    $this->redirect(GroupResource::getUrl());
                }),
        ];
    }
}
