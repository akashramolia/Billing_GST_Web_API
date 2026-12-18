<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\Accounting\CompanyProvisioner;
use App\Domain\Inventory\FifoStockService;
use App\Enums\GroupNature;
use App\Enums\SystemLedger;
use App\Models\AccountGroup;
use App\Models\FinancialYear;
use App\Models\Ledger;
use App\Models\LedgerEntry;
use App\Support\Money;
use App\Support\Tenancy\CurrentCompany;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Shared engine for Trial Balance, Group Summary, P&L and Balance Sheet (module 17).
 * Signed convention: + = Debit, − = Credit. Nothing is stored; all computed (RULES B10).
 */
final class FinalAccounts
{
    public function __construct(private readonly FifoStockService $fifo) {}

    public function fyStartFor(string $date): string
    {
        $fy = FinancialYear::query()->where('start_date', '<=', $date)->where('end_date', '>=', $date)->first();

        return $fy?->start_date->toDateString() ?? CompanyProvisioner::fyStart(CarbonImmutable::parse($date))->toDateString();
    }

    public function stockValue(string $asOf): BigDecimal
    {
        return $this->fifo->closingValue($asOf);
    }

    /** @return array<int, BigDecimal> signed sum of entries per ledger in [from, to] (null = open) */
    public function entrySums(?string $from, ?string $to): array
    {
        $rows = LedgerEntry::query()
            ->when($from, fn ($q) => $q->where('date', '>=', $from))
            ->when($to, fn ($q) => $q->where('date', '<=', $to))
            ->groupBy('ledger_id')->selectRaw('ledger_id, SUM(debit) - SUM(credit) as net')->toBase()->pluck('net', 'ledger_id');

        return $rows->map(fn ($v) => Money::of((string) $v))->all();
    }

    /** @return array<int, string> group id => nature value, following parents */
    public function groupNatures(): array
    {
        return AccountGroup::query()->pluck('nature', 'id')->map(fn ($n) => $n instanceof GroupNature ? $n->value : (string) $n)->all();
    }

    /**
     * Ledger closing balances for a Trial Balance as of $to, FY-aware.
     *
     * @return array{ledgers: array<int, BigDecimal>, opening_stock: BigDecimal, difference: BigDecimal}
     */
    public function trialBalance(string $to): array
    {
        $company = app(CurrentCompany::class)->require();
        $fyStart = $this->fyStartFor($to);
        $firstFy = $fyStart <= $company->books_begin_date->toDateString();
        $natures = $this->groupNatures();
        $ledgers = Ledger::withTrashed()->get();
        $all = $this->entrySums(null, $to);
        $current = $this->entrySums($fyStart, $to);
        $prior = $this->entrySums(null, CarbonImmutable::parse($fyStart)->subDay()->toDateString());

        $out = [];
        $priorPl = BigDecimal::zero();
        foreach ($ledgers as $l) {
            $isPl = ! in_array($natures[$l->group_id] ?? 'asset', ['asset', 'liability'], true);
            if ($isPl) {
                $bal = ($current[$l->id] ?? BigDecimal::zero())->plus($firstFy ? $l->signedOpening() : BigDecimal::zero());
                if (! $firstFy) {
                    $priorPl = $priorPl->plus($l->signedOpening())->plus($prior[$l->id] ?? BigDecimal::zero());
                }
            } else {
                $bal = $l->signedOpening()->plus($all[$l->id] ?? BigDecimal::zero());
            }
            $out[$l->id] = $bal;
        }

        $openingStock = $this->stockValue(CarbonImmutable::parse($fyStart)->subDay()->toDateString());
        $booksOpeningStock = $this->stockValue(CarbonImmutable::parse($company->booksBeginDate())->subDay()->toDateString());
        if (! $firstFy) {
            // Profit of earlier years: −(P&L ledgers) + closing stock of last year − stock we started the books with.
            $priorProfit = $priorPl->negated()->plus($openingStock)->minus($booksOpeningStock);
            $plId = (int) Ledger::query()->where('system_key', SystemLedger::ProfitLoss->value)->value('id');
            $out[$plId] = ($out[$plId] ?? BigDecimal::zero())->minus($priorProfit);
        }

        $sum = Money::sum($out)->plus($openingStock);

        return ['ledgers' => $out, 'opening_stock' => $openingStock, 'difference' => $sum->negated()];
    }

    /**
     * Signed (+Dr) balance of every income/expense ledger for a period inside one FY (opening
     * balances count only in the books' first year).
     *
     * @return array<int, BigDecimal>
     */
    public function plBalances(string $from, string $to): array
    {
        $company = app(CurrentCompany::class)->require();
        $fyStart = $this->fyStartFor($to);
        $firstFy = $fyStart <= $company->books_begin_date->toDateString();
        $groups = AccountGroup::query()->get()->keyBy('id');
        $sums = $this->entrySums($from, $to);
        $includeOpening = $firstFy && $from <= $company->books_begin_date->toDateString();
        $out = [];
        foreach (Ledger::withTrashed()->get() as $l) {
            $primary = $this->primaryOf($groups, $l->group_id);
            if ($primary === null || $primary->nature->isBalanceSheet()) {
                continue;
            }
            $out[$l->id] = ($sums[$l->id] ?? BigDecimal::zero())->plus($includeOpening ? $l->signedOpening() : BigDecimal::zero());
        }

        return $out;
    }

    /**
     * Profit & Loss for a period inside one FY.
     *
     * @return array<string, mixed>
     */
    public function profitAndLoss(string $from, string $to): array
    {
        $groups = AccountGroup::query()->get()->keyBy('id');
        $balances = $this->plBalances($from, $to);

        $sections = ['sales' => [], 'direct_income' => [], 'purchase' => [], 'direct_expenses' => [], 'indirect_income' => [], 'indirect_expenses' => []];
        foreach (Ledger::withTrashed()->whereIn('id', array_keys($balances))->get() as $l) {
            $primary = $this->primaryOf($groups, $l->group_id);
            $bal = $balances[$l->id];
            if ($primary === null || $bal->isZero()) {
                continue;
            }
            $key = $primary->system_key && array_key_exists($primary->system_key, $sections)
                ? $primary->system_key
                : ($primary->nature === GroupNature::Income ? ($primary->affects_gross_profit ? 'direct_income' : 'indirect_income') : ($primary->affects_gross_profit ? 'direct_expenses' : 'indirect_expenses'));
            $isIncome = in_array($key, ['sales', 'direct_income', 'indirect_income'], true);
            $sections[$key][] = ['ledger_id' => $l->id, 'name' => $l->name, 'group' => $groups[$l->group_id]->name ?? '', 'amount' => $isIncome ? $bal->negated() : $bal];
        }

        $total = fn (string $k) => Money::sum(array_column($sections[$k], 'amount'));
        $openingStock = $this->stockValue(CarbonImmutable::parse($from)->subDay()->toDateString());
        $closingStock = $this->stockValue($to);

        $grossProfit = $total('sales')->plus($total('direct_income'))->plus($closingStock)
            ->minus($openingStock)->minus($total('purchase'))->minus($total('direct_expenses'));
        $netProfit = $grossProfit->plus($total('indirect_income'))->minus($total('indirect_expenses'));

        return [
            'sections' => array_map(fn ($rows) => array_map(fn ($r) => ['amount' => Money::str($r['amount'])] + $r, $rows), $sections),
            'totals' => array_map(fn ($k) => Money::str($total($k)), array_combine(array_keys($sections), array_keys($sections))),
            'opening_stock' => Money::str($openingStock),
            'closing_stock' => Money::str($closingStock),
            'gross_profit' => Money::str($grossProfit),
            'net_profit' => Money::str($netProfit),
            'net_profit_raw' => $netProfit,
            'closing_stock_raw' => $closingStock,
        ];
    }

    /** @param Collection<int, AccountGroup> $groups */
    public function primaryOf($groups, int $groupId): ?AccountGroup
    {
        $g = $groups->get($groupId);
        $guard = 0;
        while ($g !== null && $g->parent_id !== null && $guard++ < 50) {
            $g = $groups->get($g->parent_id);
        }

        return $g;
    }
}
