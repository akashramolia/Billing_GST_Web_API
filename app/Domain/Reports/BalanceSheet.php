<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Enums\GroupNature;
use App\Enums\SystemLedger;
use App\Models\AccountGroup;
use App\Models\Ledger;
use App\Support\Money;
use Brick\Math\BigDecimal;

/** Balance Sheet as of a date (module 17 #8). Current-year profit shown under Capital; closing stock under Current Assets. */
class BalanceSheet extends Report
{
    public function __construct(private readonly FinalAccounts $fa) {}

    public function key(): string
    {
        return 'balance-sheet';
    }

    public function title(): string
    {
        return 'Balance Sheet';
    }

    public function columns(array $filters): array
    {
        return [
            ['key' => 'side', 'label' => 'Side', 'type' => 'text'],
            ['key' => 'name', 'label' => 'Particulars', 'type' => 'text'],
            ['key' => 'amount', 'label' => 'Amount', 'type' => 'money'],
        ];
    }

    protected function rows(array $f): array
    {
        $tb = $this->fa->trialBalance($f['to']);
        $fyStart = $this->fa->fyStartFor($f['to']);
        $pl = $this->fa->profitAndLoss($fyStart, $f['to']);
        $groups = AccountGroup::query()->orderBy('sort')->get()->keyBy('id');
        $ledgers = Ledger::withTrashed()->get();
        $plLedgerId = (int) Ledger::query()->where('system_key', SystemLedger::ProfitLoss->value)->value('id');

        $byPrimary = [];
        foreach ($ledgers as $l) {
            $primary = $this->fa->primaryOf($groups, $l->group_id);
            if ($primary === null || ! $primary->nature->isBalanceSheet()) {
                continue;
            }
            $bal = $tb['ledgers'][$l->id] ?? BigDecimal::zero();
            if ($l->id === $plLedgerId) {
                // Profit & Loss A/c = earlier years' profit (in TB) + this year's profit.
                $bal = $bal->minus(Money::of($pl['net_profit']));
            }
            $byPrimary[$primary->id] = ($byPrimary[$primary->id] ?? BigDecimal::zero())->plus($bal);
        }

        $rows = [];
        $liab = BigDecimal::zero();
        $assets = BigDecimal::zero();
        foreach ($groups->whereNull('parent_id') as $g) {
            if (! $g->nature->isBalanceSheet()) {
                continue;
            }
            $bal = $byPrimary[$g->id] ?? BigDecimal::zero();
            if ($g->system_key === 'current_assets') {
                $bal = $bal->plus($pl['closing_stock_raw']);
            }
            if ($bal->isZero()) {
                continue;
            }
            if ($g->nature === GroupNature::Liability) {
                $liab = $liab->plus($bal->negated());
                $rows[] = ['side' => 'Liabilities', 'name' => $g->name, 'amount' => Money::str($bal->negated()), 'group_id' => $g->id];
            } else {
                $assets = $assets->plus($bal);
                $rows[] = ['side' => 'Assets', 'name' => $g->name, 'amount' => Money::str($bal), 'group_id' => $g->id];
            }
        }
        $diff = $assets->minus($liab);
        if (! $diff->isZero()) {
            $rows[] = ['side' => 'Liabilities', 'name' => 'Difference in opening balances', 'amount' => Money::str($diff), 'group_id' => null];
            $liab = $liab->plus($diff);
        }

        return [$rows, ['liabilities' => Money::str($liab), 'assets' => Money::str($assets), 'net_profit' => $pl['net_profit'], 'closing_stock' => $pl['closing_stock']]];
    }
}
