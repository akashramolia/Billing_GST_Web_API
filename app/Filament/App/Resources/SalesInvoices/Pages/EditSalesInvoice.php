<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\SalesInvoices\Pages;

use App\Filament\App\Resources\SalesInvoices\SalesInvoiceResource;
use App\Filament\App\Support\EditsVoucher;
use Filament\Resources\Pages\EditRecord;

class EditSalesInvoice extends EditRecord
{
    use EditsVoucher;

    protected static string $resource = SalesInvoiceResource::class;
}
