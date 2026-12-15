<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Models\AccountGroup;
use App\Models\Ledger;
use App\Support\Money;
use Brick\Math\BigDecimal;

/**
 * Trial Balance (ledger-wise or group-wise) and Group Summary (module 17 #5, #6).
 * filters: to, view = ledger|group, group_id (for group summary)
 */
class TrialBalance extends Report
{
    public function __construct(private readonly FinalAccounts $fa, private readonly string $mode = 'trial') {}

    public function key(): string
    {
        return $this->mode === 'group' ? 'group-summary' : 'trial-balance';
    }

    public function title(): string
    {
        return $this->mode === 'group' ? 'Group Summary' : 'Trial Balance';
    }

    public function columns(array $filters): array
    {
        return [
            ['key' => 'name', 'label' => 'Particulars', 'type' => 'text'],
            ['key' => 'debit', 'label' => 'Debit', 'type' => 'money'],
            ['key' => 'credit', 'label' => 'Credit', 'type' => 'money'],
        ];
    }

    protected function rows(array $f): array
    {
        $tb = $this->fa->trialBalance($f['to']);
        $groups = AccountGroup::query()->orderBy('sort')->orderBy('name')->get()->keyBy('id');
        $ledgers = Ledger::withTrashed()->orderBy('name')->get();
        $view = $f['view'] ?? ($this->mode === 'group' ? 'group' : 'ledger');

        // Roll up ledger balances to every ancestor group.
        $groupTotals = [];
        foreach ($ledgers as $l) {
            $bal = $tb['ledgers'][$l->id] ?? BigDecimal::zero();
            $gid = $l->group_id;
            $guard = 0;
            while ($gid !== null && $guard++ < 50) {
                $groupTotals[$gid] = ($groupTotals[$gid] ?? BigDecimal::zero())->plus($bal);
                $gid = $groups[$gid]->parent_id ?? null;
            }
        }

        $rows = [];
        $line = fn (string $name, BigDecimal $bal, int $level, string $kind, ?int $id) => [
            'name' => $name, 'level' => $level, 'kind' => $kind, 'id' => $id,
            'debit' => $bal->isPositive() ? Money::str($bal) : null,
            'credit' => $bal->isNegative() ? Money::str($bal->abs()) : null,
        ];

        $rootIds = $this->mode === 'group' && ! empty($f['group_id'])
            ? [(int) $f['group_id']]
            : $groups->whereNull('parent_id')->pluck('id')->all();

        $walk = function (int $gid, int $level) use (&$walk, &$rows, $groups, $ledgers, $groupTotals, $tb, $line, $view): void {
            $total = $groupTotals[$gid] ?? BigDecimal::zero();
            $hasActivity = ! $total->isZero() || $ledgers->where('group_id', $gid)->contains(fn ($l) => ! ($tb['ledgers'][$l->id] ?? BigDecimal::zero())->isZero());
            if (! $hasActivity) {
                return;
            }
            $rows[] = $line($groups[$gid]->name, $total, $level, 'group', $gid);
            if ($view === 'group' && $level >= 1 && $this->mode !== 'group') {
                return;
            }
            foreach ($groups->where('parent_id', $gid) as $child) {
                $walk($child->id, $level + 1);
            }
            foreach ($ledgers->where('group_id', $gid) as $l) {
                $bal = $tb['ledgers'][$l->id] ?? BigDecimal::zero();
                if (! $bal->isZero() && $view !== 'group') {
                    $rows[] = $line($l->name, $bal, $level + 1, 'ledger', $l->id);
                } elseif (! $bal->isZero() && $this->mode === 'group') {
                    $rows[] = $line($l->name, $bal, $level + 1, 'ledger', $l->id);
                }
            }
        };
        foreach ($rootIds as $id) {
            $walk($id, 0);
        }

        if ($this->mode !== 'group') {
            if (! $tb['opening_stock']->isZero()) {
                $rows[] = $line('Opening Stock', $tb['opening_stock'], 0, 'stock', null);
            }
            if (! $tb['difference']->isZero()) {
                $rows[] = $line('Difference in opening balances', $tb['difference'], 0, 'difference', null);
            }
        }

        $top = array_filter($rows, fn ($r) => $r['level'] === 0);

        return [$rows, [
            'debit' => Money::str(Money::sum(array_column($top, 'debit'))),
            'credit' => Money::str(Money::sum(array_column($top, 'credit'))),
        ]];
    }
}
