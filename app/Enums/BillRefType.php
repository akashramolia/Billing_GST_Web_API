<?php

declare(strict_types=1);

namespace App\Enums;

enum BillRefType: string
{
    case New = 'new';
    case Against = 'against';
    case Advance = 'advance';
    case OnAccount = 'on_account';
}
