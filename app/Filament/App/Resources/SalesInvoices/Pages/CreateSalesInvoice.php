<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\SalesInvoices\Pages;

use App\Filament\App\Resources\SalesInvoices\SalesInvoiceResource;
use App\Filament\App\Support\CreatesVoucher;
use Filament\Resources\Pages\CreateRecord;

class CreateSalesInvoice extends CreateRecord
{
    use CreatesVoucher;

    protected static string $resource = SalesInvoiceResource::class;
}
