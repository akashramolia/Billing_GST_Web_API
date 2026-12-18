<?php

declare(strict_types=1);

namespace App\Domain\Reports;

/**
 * Profit & Loss A/c with trading section and FIFO closing stock (module 17 #7).
 * Tally or Miracle T-format (T-140): meta.statement holds the two-sided layout; rows are the same
 * figures as a flat list (side, particulars, amount).
 */
class ProfitLoss extends Report
{
    /** @var array<string, mixed>|null */
    private ?array $statement = null;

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
            ['key' => 'side', 'label' => 'Side', 'type' => 'text'],
            ['key' => 'name', 'label' => 'Particulars', 'type' => 'text'],
            ['key' => 'amount', 'label' => 'Amount', 'type' => 'money'],
        ];
    }

    public function run(array $filters): array
    {
        [$rows, $meta] = parent::run($filters);
        $meta['statement'] = $this->statement;

        return [$rows, $meta];
    }

    protected function rows(array $f): array
    {
        $pl = $this->fa->profitAndLoss($f['from'], $f['to']);
        $this->statement = (new FinalStatement($this->fa))->profitLoss($f['from'], $f['to'], FinalStatement::options($f, $this->summary));

        return [FinalStatement::flatten($this->statement), [
            'opening_stock' => $pl['opening_stock'], 'closing_stock' => $pl['closing_stock'],
            'gross_profit' => $pl['gross_profit'], 'net_profit' => $pl['net_profit'], 'sections' => $pl['totals'],
        ]];
    }
}
