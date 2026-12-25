<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\ProformaInvoices\Pages;

use App\Filament\App\Resources\ProformaInvoices\ProformaInvoiceResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListProformaInvoices extends ListRecords
{
    protected static string $resource = ProformaInvoiceResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
