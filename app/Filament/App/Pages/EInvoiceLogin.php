<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

/** Tools & utilities → E-invoice login (module 28). */
class EInvoiceLogin extends EwayBillLogin
{
    protected const SERVICE = 'einvoice';

    protected static ?string $navigationLabel = 'E-invoice login';

    protected static ?int $navigationSort = 5;

    protected static ?string $title = 'E-invoice login';

    protected static ?string $slug = 'e-invoice-login';
}
