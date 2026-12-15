<?php

declare(strict_types=1);

namespace App\Enums;

enum PaymentMode: string
{
    case Cash = 'cash';
    case Bank = 'bank';
    case Upi = 'upi';
    case Cheque = 'cheque';

    public function label(): string
    {
        return match ($this) {
            self::Cash => 'Cash',
            self::Bank => 'Bank Transfer',
            self::Upi => 'UPI',
            self::Cheque => 'Cheque',
        };
    }
}
