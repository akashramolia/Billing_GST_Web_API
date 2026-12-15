<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Enums\VoucherType;

class PurchaseRegister extends SalesRegister
{
    protected VoucherType $type = VoucherType::Purchase;

    public function key(): string
    {
        return 'purchase-register';
    }

    public function title(): string
    {
        return 'Purchase Register';
    }
}
