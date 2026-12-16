<?php

declare(strict_types=1);

namespace App\Domain\Accounting;

use App\Models\Ledger;
use App\Models\LedgerEntry;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * Balances are always computed from opening + ledger_entries (RULES B10).
 * Signed convention: positive = Debit, negative = Credit.
 */
final class LedgerBalances
{
    /**
     * Movement (Dr − Cr) per ledger in a date range.
     *
     * @param  list<int>|null  $ledgerIds
     * @return array<int, array{debit: BigDecimal, credit: BigDecimal}>
     */
    public function movements(?string $from, ?string $to, ?array $ledgerIds = null): array
    {
        $rows = LedgerEntry::query()
            ->when($from, fn ($q) => $q->where('date', '>=', $from))
            ->when($to, fn ($q) => $q->where('date', '<=', $to))
            ->when($ledgerIds !== null, fn ($q) => $q->whereIn('ledger_id', $ledgerIds))
            ->groupBy('ledger_id')
            ->selectRaw('ledger_id, SUM(debit) as dr, SUM(credit) as cr')
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->ledger_id] = ['debit' => Money::of((string) $r->getAttribute('dr'))->toScale(2), 'credit' => Money::of((string) $r->getAttribute('cr'))->toScale(2)];
        }

        return $out;
    }

    /**
     * Signed closing balance per ledger as of a date (inclusive), including opening balance.
     *
     * @param  list<int>|null  $ledgerIds
     * @return array<int, BigDecimal>
     */
    public function closing(?string $asOf = null, ?array $ledgerIds = null): array
    {
        $movements = $this->movements(null, $asOf, $ledgerIds);
        $ledgers = Ledger::withTrashed()->when($ledgerIds !== null, fn ($q) => $q->whereIn('id', $ledgerIds))->get(['id', 'opening_balance', 'opening_type']);
        $out = [];
        foreach ($ledgers as $l) {
            $m = $movements[$l->id] ?? null;
            $out[$l->id] = $l->signedOpening()->plus($m ? $m['debit']->minus($m['credit']) : BigDecimal::zero())->toScale(2);
        }

        return $out;
    }

    /** Signed opening balance at the start of a date (i.e. closing of the previous day). */
    public function openingOn(Ledger $ledger, string $date): BigDecimal
    {
        $prev = CarbonImmutable::parse($date)->subDay()->toDateString();

        return $this->closing($prev, [$ledger->id])[$ledger->id] ?? BigDecimal::zero();
    }

    public function balance(Ledger $ledger, ?string $asOf = null): BigDecimal
    {
        return $this->closing($asOf, [$ledger->id])[$ledger->id] ?? BigDecimal::zero();
    }
}
