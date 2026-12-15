<?php

declare(strict_types=1);

namespace App\Domain\Reports;

/** Profit & Loss A/c with trading section and FIFO closing stock (module 17 #7). */
class ProfitLoss extends Report
{
    public function __construct(private readonly FinalAccounts $fa, private readonly bool $summary = false) {}

    public function key(): string
    {
        return $this->summary ? 'pl-summary' : 'profit-loss';
    }

    public function title(): string
    {
        return $this->summary ? 'Profit & Loss Summary' : 'Profit & Loss Account';
    }

    public function columns(array $filters): array
    {
        return [
            ['key' => 'section', 'label' => 'Section', 'type' => 'text'],
            ['key' => 'name', 'label' => 'Particulars', 'type' => 'text'],
            ['key' => 'amount', 'label' => 'Amount', 'type' => 'money'],
        ];
    }

    protected function rows(array $f): array
    {
        $pl = $this->fa->profitAndLoss($f['from'], $f['to']);
        $labels = [
            'sales' => 'Sales Accounts', 'direct_income' => 'Direct Income', 'purchase' => 'Purchase Accounts',
            'direct_expenses' => 'Direct Expenses', 'indirect_income' => 'Indirect Income', 'indirect_expenses' => 'Indirect Expenses',
        ];
        $rows = [];
        $push = function (string $section, string $name, string $amount, string $kind = 'line') use (&$rows) {
            $rows[] = ['section' => $section, 'name' => $name, 'amount' => $amount, 'kind' => $kind];
        };

        $push('Trading', 'Opening Stock', $pl['opening_stock'], 'stock');
        foreach (['purchase', 'direct_expenses', 'sales', 'direct_income'] as $k) {
            $push('Trading', $labels[$k], $pl['totals'][$k], 'group');
            if (! $this->summary) {
                foreach ($pl['sections'][$k] as $r) {
                    $push('Trading', '   '.$r['name'], $r['amount']);
                }
            }
        }
        $push('Trading', 'Closing Stock', $pl['closing_stock'], 'stock');
        $push('Trading', 'Gross Profit', $pl['gross_profit'], 'result');
        foreach (['indirect_income', 'indirect_expenses'] as $k) {
            $push('Profit & Loss', $labels[$k], $pl['totals'][$k], 'group');
            if (! $this->summary) {
                foreach ($pl['sections'][$k] as $r) {
                    $push('Profit & Loss', '   '.$r['name'], $r['amount']);
                }
            }
        }
        $push('Profit & Loss', str_starts_with($pl['net_profit'], '-') ? 'Net Loss' : 'Net Profit', ltrim($pl['net_profit'], '-'), 'result');

        return [$rows, [
            'opening_stock' => $pl['opening_stock'], 'closing_stock' => $pl['closing_stock'],
            'gross_profit' => $pl['gross_profit'], 'net_profit' => $pl['net_profit'], 'sections' => $pl['totals'],
        ]];
    }
}
