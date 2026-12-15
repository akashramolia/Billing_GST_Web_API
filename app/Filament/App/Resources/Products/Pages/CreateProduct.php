<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Products\Pages;

use App\Actions\Masters\ProductActions;
use App\Filament\App\Resources\Products\ProductResource;
use App\Filament\Concerns\RunsDomainActions;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateProduct extends CreateRecord
{
    use RunsDomainActions;

    protected static string $resource = ProductResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return $this->domain(fn () => app(ProductActions::class)->save(EditProduct::strings($data)));
    }
}
