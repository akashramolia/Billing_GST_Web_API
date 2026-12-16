<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Clients\Pages;

use App\Actions\Masters\LedgerActions;
use App\Filament\App\Resources\Clients\ClientResource;
use App\Filament\Concerns\RunsDomainActions;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateClient extends CreateRecord
{
    use RunsDomainActions;

    protected static string $resource = ClientResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return $this->domain(fn () => app(LedgerActions::class)->save($data, null, ClientResource::partyType()));
    }
}
