<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\ProformaInvoices\Pages;

use App\Filament\App\Resources\ProformaInvoices\ProformaInvoiceResource;
use App\Filament\App\Support\CreatesVoucher;
use Filament\Resources\Pages\CreateRecord;

class CreateProformaInvoice extends CreateRecord
{
    use CreatesVoucher;

    protected static string $resource = ProformaInvoiceResource::class;
}
