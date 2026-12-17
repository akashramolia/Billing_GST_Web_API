<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Domain\Accounting\LedgerBalances;
use App\Domain\Inventory\FifoStockService;
use App\Support\Money;
use Closure;
use Filament\Tables\Columns\Summarizers\Count;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\Summarizers\Summarizer;
use Illuminate\Database\Query\Builder;

/**
 * Totals row for every table (T-106, rule in docs/STANDARDS.md): money/qty columns are summed over the
 * whole filtered result (not only the visible page); tables without amounts show a record count.
 */
final class Totals
{
    /** Sum of a DECIMAL money column, formatted like the column. */
    public static function money(string $label = 'Total'): Sum
    {
        return Sum::make()->label($label)->formatStateUsing(fn ($state) => '₹ '.Money::format((string) ($state ?? '0')));
    }

    /** Sum of several money columns (e.g. CGST+SGST+IGST) over the filtered rows. @param list<string> $columns */
    public static function moneyOf(array $columns, string $label = 'Total'): Summarizer
    {
        return self::using(function (Builder $query) use ($columns): string {
            $row = (array) $query->selectRaw(implode(', ', array_map(fn ($c) => "coalesce(sum({$c}), 0) as {$c}", $columns)))->first();

            return '₹ '.Money::format(Money::sum(array_map(fn ($c) => (string) ($row[$c] ?? '0'), $columns)));
        }, $label);
    }

    public static function count(string $label = 'Records'): Count
    {
        return Count::make()->label($label);
    }

    /** Closing balances of the filtered ledgers: "Dr 1,000.00 · Cr 500.00". */
    public static function ledgerBalances(): Summarizer
    {
        return self::using(function (Builder $query): string {
            $ids = $query->pluck('id')->map(fn ($id) => (int) $id)->all();
            $dr = Money::zero();
            $cr = Money::zero();
            foreach (app(LedgerBalances::class)->closing(null, $ids) as $b) {
                $b->isNegative() ? $cr = $cr->plus($b->abs()) : $dr = $dr->plus($b);
            }

            return 'Dr '.Money::format($dr).' · Cr '.Money::format($cr);
        }, 'Total');
    }

    /** FIFO stock value of the filtered products as of today. */
    public static function stockValue(): Summarizer
    {
        return self::using(function (Builder $query): string {
            $ids = $query->pluck('id')->map(fn ($id) => (int) $id)->all();
            $pos = app(FifoStockService::class)->positionAsOf(now()->toDateString(), $ids);

            return 'Value ₹ '.Money::format(Money::sum(array_map(fn ($p) => $p['value'], $pos)));
        }, 'Stock value');
    }

    /** @param Closure(Builder): string $using */
    public static function using(Closure $using, string $label): Summarizer
    {
        return Summarizer::make()->label($label)->using($using);
    }
}
