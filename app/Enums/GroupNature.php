<?php

declare(strict_types=1);

namespace App\Enums;

enum GroupNature: string
{
    case Asset = 'asset';
    case Liability = 'liability';
    case Income = 'income';
    case Expense = 'expense';

    public function label(): string
    {
        return match ($this) {
            self::Asset => 'Assets',
            self::Liability => 'Liabilities',
            self::Income => 'Income',
            self::Expense => 'Expenses',
        };
    }

    public function isBalanceSheet(): bool
    {
        return $this === self::Asset || $this === self::Liability;
    }
}
