<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Groups\Pages;

use App\Actions\Masters\GroupActions;
use App\Filament\App\Resources\Groups\GroupResource;
use App\Filament\Concerns\RunsDomainActions;
use App\Models\AccountGroup;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateGroup extends CreateRecord
{
    use RunsDomainActions;

    protected static string $resource = GroupResource::class;

    /** "Add sub-group" from a group's row opens this page with ?parent= (app: groups/new?parent=). */
    protected function afterFill(): void
    {
        $parent = request()->integer('parent');
        if ($parent > 0 && AccountGroup::query()->whereKey($parent)->exists()) {
            $this->data['parent_id'] = $parent;
        }
    }

    protected function handleRecordCreation(array $data): Model
    {
        return $this->domain(fn () => app(GroupActions::class)->save($data));
    }
}
