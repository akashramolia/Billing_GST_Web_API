<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Groups\Pages;

use App\Actions\Masters\GroupActions;
use App\Filament\App\Resources\Groups\GroupResource;
use App\Filament\Concerns\RunsDomainActions;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateGroup extends CreateRecord
{
    use RunsDomainActions;

    protected static string $resource = GroupResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return $this->domain(fn () => app(GroupActions::class)->save($data));
    }
}
