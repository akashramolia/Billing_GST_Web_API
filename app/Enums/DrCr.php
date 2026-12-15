<?php

declare(strict_types=1);

namespace App\Enums;

enum DrCr: string
{
    case Dr = 'dr';
    case Cr = 'cr';

    public function opposite(): self
    {
        return $this === self::Dr ? self::Cr : self::Dr;
    }
}
