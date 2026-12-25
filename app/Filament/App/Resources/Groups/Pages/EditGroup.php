<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Groups\Pages;

use App\Actions\Masters\GroupActions;
use App\Filament\App\Resources\Groups\GroupResource;
use App\Filament\App\Support\HistoryAction;
use App\Filament\App\Support\ReadOnlyWithoutEdit;
use App\Filament\Concerns\RunsDomainActions;
use App\Filament\Support\Records;
use App\Models\AccountGroup;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditGroup extends EditRecord
{
    use ReadOnlyWithoutEdit;
    use RunsDomainActions;

    protected static string $resource = GroupResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $group = Records::as($record, AccountGroup::class);
        $data['parent_id'] ??= $group->is_system ? $group->parent_id : null;

        return $this->domain(fn () => app(GroupActions::class)->save($data, $group));
    }

    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([
                HistoryAction::make(),
                Action::make('delete')->color('danger')->icon('heroicon-o-trash')->requiresConfirmation()
                    ->visible(fn (): bool => GroupResource::may('delete') && ! Records::as($this->record, AccountGroup::class)->is_system)
                    ->action(function () {
                        $this->domain(fn () => app(GroupActions::class)->delete(Records::as($this->record, AccountGroup::class)));
                        $this->redirect(GroupResource::getUrl());
                    }),
            ])->label('More')->icon('heroicon-m-ellipsis-vertical')->button()->color('gray'),
        ];
    }
}
