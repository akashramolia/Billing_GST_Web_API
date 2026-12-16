<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Receipts\Pages;

use App\Filament\App\Resources\Receipts\ReceiptResource;
use App\Filament\App\Support\CreatesVoucher;
use Filament\Resources\Pages\CreateRecord;

class CreateReceipt extends CreateRecord
{
    use CreatesVoucher;

    protected static string $resource = ReceiptResource::class;
}
