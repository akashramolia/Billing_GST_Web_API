<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\ProformaInvoices\Pages;

use App\Filament\App\Resources\ProformaInvoices\ProformaInvoiceResource;
use App\Filament\App\Support\EditsVoucher;
use Filament\Resources\Pages\EditRecord;

class EditProformaInvoice extends EditRecord
{
    use EditsVoucher;

    protected static string $resource = ProformaInvoiceResource::class;
}
