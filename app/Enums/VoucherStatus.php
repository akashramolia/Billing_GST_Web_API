<?php

declare(strict_types=1);

namespace App\Enums;

enum VoucherStatus: string
{
    case Posted = 'posted';
    case Cancelled = 'cancelled';
}
