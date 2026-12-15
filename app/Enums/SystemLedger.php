<?php

declare(strict_types=1);

namespace App\Enums;

/** Ledgers created for every company (ARCHITECTURE §8.7). Value = ledgers.system_key. */
enum SystemLedger: string
{
    case Cash = 'cash';
    case ProfitLoss = 'profit_loss';
    case Sales = 'sales';
    case Purchase = 'purchase';
    case SalesReturn = 'sales_return';
    case PurchaseReturn = 'purchase_return';
    case OutputCgst = 'output_cgst';
    case OutputSgst = 'output_sgst';
    case OutputIgst = 'output_igst';
    case InputCgst = 'input_cgst';
    case InputSgst = 'input_sgst';
    case InputIgst = 'input_igst';
    case RoundOff = 'round_off';

    public function defaultName(): string
    {
        return match ($this) {
            self::Cash => 'Cash',
            self::ProfitLoss => 'Profit & Loss A/c',
            self::Sales => 'Sales',
            self::Purchase => 'Purchase',
            self::SalesReturn => 'Sales Return',
            self::PurchaseReturn => 'Purchase Return',
            self::OutputCgst => 'Output CGST',
            self::OutputSgst => 'Output SGST',
            self::OutputIgst => 'Output IGST',
            self::InputCgst => 'Input CGST',
            self::InputSgst => 'Input SGST',
            self::InputIgst => 'Input IGST',
            self::RoundOff => 'Round Off',
        };
    }

    /** system_key of the group the ledger is created under. */
    public function groupKey(): string
    {
        return match ($this) {
            self::Cash => 'cash_in_hand',
            self::ProfitLoss => 'capital',
            self::Sales, self::SalesReturn => 'sales',
            self::Purchase, self::PurchaseReturn => 'purchase',
            self::OutputCgst, self::OutputSgst, self::OutputIgst,
            self::InputCgst, self::InputSgst, self::InputIgst => 'duties_taxes',
            self::RoundOff => 'indirect_expenses',
        };
    }
}
