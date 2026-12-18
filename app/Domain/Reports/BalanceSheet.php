<?php

declare(strict_types=1);

namespace App\Domain\Reports;


/**
 * Balance Sheet as of a date (module 17 #8), Tally or Miracle T-format (T-140). meta.statement holds
 * the two-sided layout; rows are the same figures as a flat list.
 */
class BalanceSheet extends Report
{
    /** @var array<string, mixed>|null */
    private ?array $statement = null;

    public function __construct(private readonly FinalAccounts $fa) {}

    public function run(array $filters): array
    {
        [$rows, $meta] = parent::run($filters);
        $meta['statement'] = $this->statement;

        return [$rows, $meta];
    }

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
        $st = (new FinalStatement($this->fa))->balanceSheet($f['to'], FinalStatement::options($f));
        $this->statement = $st;
        $s = $st['sections'][0];
        $pl = $this->fa->profitAndLoss($this->fa->fyStartFor($f['to']), $f['to']);

        return [FinalStatement::flatten($st), [
            'liabilities' => $s['left_total'], 'assets' => $s['right_total'],
            'net_profit' => $pl['net_profit'], 'closing_stock' => $pl['closing_stock'],
        ]];
    }
}
