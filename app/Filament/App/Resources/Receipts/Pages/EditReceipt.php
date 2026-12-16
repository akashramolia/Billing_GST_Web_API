<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Receipts\Pages;

use App\Filament\App\Resources\Receipts\ReceiptResource;
use App\Filament\App\Support\EditsVoucher;
use Filament\Resources\Pages\EditRecord;

class EditReceipt extends EditRecord
{
    use EditsVoucher;

    protected static string $resource = ReceiptResource::class;
}
