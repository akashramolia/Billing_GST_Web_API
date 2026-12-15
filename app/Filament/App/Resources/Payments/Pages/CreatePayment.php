<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Payments\Pages;

use App\Filament\App\Resources\Payments\PaymentResource;
use App\Filament\App\Support\CreatesVoucher;
use Filament\Resources\Pages\CreateRecord;

class CreatePayment extends CreateRecord
{
    use CreatesVoucher;

    protected static string $resource = PaymentResource::class;
}
