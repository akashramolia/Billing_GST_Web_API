<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Payments;

use App\Enums\VoucherType;
use App\Filament\App\Support\VoucherResourceBase;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class PaymentResource extends VoucherResourceBase
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCreditCard;

    protected static string|UnitEnum|null $navigationGroup = 'Accounting voucher';

    protected static ?string $navigationLabel = 'Payment voucher';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'payment';

    protected static ?string $slug = 'payments';

    public static function type(): VoucherType
    {
        return VoucherType::Payment;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPayments::route('/'),
            'create' => Pages\CreatePayment::route('/create'),
            'edit' => Pages\EditPayment::route('/{record}/edit'),
        ];
    }
}
