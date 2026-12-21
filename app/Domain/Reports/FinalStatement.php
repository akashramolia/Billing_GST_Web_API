<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Enums\GroupNature;
use App\Enums\SystemLedger;
use App\Models\AccountGroup;
use App\Models\Ledger;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Two-sided ("T") Profit & Loss and Balance Sheet in Tally or Miracle style (module 17, T-142).
 *
 * Tally:   P&L = Trading part (Opening Stock, Purchase, Direct exp | Sales, Direct inc, Closing Stock,
 *          Gross Profit c/o) then P&L part (Indirect exp, Nett Profit | Gross Profit b/f, Indirect inc).
 *          Blocks are primary groups; detailed shows their ledgers and sub-groups (expand = all levels).
 *          Balance Sheet shows Profit & Loss A/c with Opening Balance / Current Period / Less: Transferred.
 * Miracle: P&L = Income on the left, Expense on the right, Net Profit transferred to the capital
 *          ledgers with each one's share. Blocks are the ledgers' own groups; the amount comes before the
 *          name and the group total sits under the amounts.
 *
 * A balance-sheet group goes to the side its balance falls on (a liability group with a debit balance
 * shows under Assets), as both packages do; a ledger against its block's side shows as (-).
 * All maths in BigDecimal (RULES D1); output amounts are strings.
 */
final class FinalStatement
{
    public const FORMATS = ['tally' => 'Standard T-format', 'miracle' => 'Amount-first T-format'];

    public const SCALES = ['none' => 1, 'thousands' => 1000, 'lakhs' => 100000, 'crores' => 10000000];

    /** @var Collection<int, AccountGroup> */
    private Collection $groups;

    /** @var array<int, list<int>> parent id => child group ids (sorted) */
    private array $children = [];

    /** @var array<int, list<array{id: int, name: string, bal: BigDecimal}>> group id => ledgers */
    private array $ledgersIn = [];

    /** @var array<string, mixed> */
    private array $o = [];

    public function __construct(private readonly FinalAccounts $fa) {}

    /**
     * Options from the request (`style` = tally|miracle, …), with defaults. Shared by web, API, PDF and Excel.
     *
     * @param  array<string, mixed>  $f
     * @return array{format: string, detail: string, layout: string, expand: bool, percent: bool, scale: string, show_zero: bool, profit_to_capital: bool, gross_profit: bool}
     */
    public static function options(array $f, bool $condensed = false): array
    {
        $bool = fn (string $k, bool $d) => array_key_exists($k, $f) && $f[$k] !== null && $f[$k] !== '' ? filter_var($f[$k], FILTER_VALIDATE_BOOLEAN) : $d;
        $format = in_array($f['style'] ?? null, array_keys(self::FORMATS), true) ? $f['style'] : 'tally';

        return [
            'format' => $format,
            'detail' => $condensed ? 'condensed' : (in_array($f['detail'] ?? null, ['detailed', 'condensed'], true) ? $f['detail'] : 'detailed'),
            'layout' => in_array($f['layout'] ?? null, ['horizontal', 'vertical'], true) ? $f['layout'] : 'horizontal',
            'expand' => $bool('expand', false),
            'percent' => $bool('percent', false),
            'scale' => array_key_exists((string) ($f['scale'] ?? ''), self::SCALES) ? (string) $f['scale'] : 'none',
            'show_zero' => $bool('show_zero', false),
            'profit_to_capital' => $bool('profit_to_capital', $format === 'miracle'),
            'gross_profit' => $bool('gross_profit', $format === 'tally'),
        ];
    }

    /**
     * @param  array<string, mixed>  $opts  from options()
     * @return array<string, mixed>
     */
    public function profitLoss(string $from, string $to, array $opts): array
    {
        $this->o = $opts;
        $this->load($this->fa->plBalances($from, $to));
        $pl = $this->fa->profitAndLoss($from, $to);
        $opening = Money::of($pl['opening_stock']);
        $closing = Money::of($pl['closing_stock']);
        $gp = Money::of($pl['gross_profit']);
        $np = Money::of($pl['net_profit']);
        $miracle = $opts['format'] === 'miracle';

        $primaries = $this->groups->whereNull('parent_id')->filter(fn ($g) => ! $g->nature->isBalanceSheet())->sortBy('sort');
        $blocks = ['di' => [], 'de' => [], 'ii' => [], 'ie' => []];
        foreach ($primaries as $g) {
            $slot = ($g->affects_gross_profit ? 'd' : 'i').($g->nature === GroupNature::Income ? 'i' : 'e');
            $sign = $g->nature === GroupNature::Income ? -1 : 1;
            foreach ($miracle ? $this->miracleBlocks($g, $sign) : [$this->tallyBlock($g, $sign)] as $b) {
                if ($b !== null) {
                    $blocks[$slot][] = $b;
                }
            }
        }
        $stock = fn (string $name, BigDecimal $amt) => $miracle && $amt->isZero() && ! $opts['show_zero'] ? [] : [self::block($name, $amt, 'stock')];

        $sections = [];
        if ($opts['gross_profit']) {
            $gpLeft = $gp->isPositive() ? [self::block($miracle ? 'Gross Profit' : 'Gross Profit c/o', $gp, 'carry')] : [];
            $glRight = $gp->isNegative() ? [self::block($miracle ? 'Gross Loss' : 'Gross Loss c/o', $gp->abs(), 'carry')] : [];
            $exp = [...$stock('Opening Stock', $opening), ...$blocks['de'], ...$gpLeft];
            $inc = [...$blocks['di'], ...$stock('Closing Stock', $closing), ...$glRight];
            $sections[] = ['title' => 'Trading Account', 'expense' => $exp, 'income' => $inc];

            $exp = [...($gp->isNegative() ? [self::block($miracle ? 'Gross Loss' : 'Gross Loss b/f', $gp->abs(), 'carry')] : []), ...$blocks['ie']];
            $inc = [...($gp->isPositive() ? [self::block($miracle ? 'Gross Profit' : 'Gross Profit b/f', $gp, 'carry')] : []), ...$blocks['ii']];
        } else {
            $exp = [...$stock('Opening Stock', $opening), ...$blocks['de'], ...$blocks['ie']];
            $inc = [...$blocks['di'], ...$stock('Closing Stock', $closing), ...$blocks['ii']];
        }
        if ($np->isNegative()) {
            $inc[] = $this->netBlock($np, $miracle);
        } else {
            $exp[] = $this->netBlock($np, $miracle);
        }
        $sections[] = ['title' => $opts['gross_profit'] ? 'Profit & Loss Account' : null, 'expense' => $exp, 'income' => $inc];

        $out = [];
        foreach ($sections as $s) {
            [$l, $r] = $miracle ? [$s['income'], $s['expense']] : [$s['expense'], $s['income']];
            $out[] = $this->section($s['title'], $l, $r);
        }

        return $this->wrap('pl', $out, $miracle ? ['Income Particulars', 'Expense Particulars'] : ['Particulars', 'Particulars'], self::periodLabel($from, $to, $opts['format']));
    }

    /**
     * @param  array<string, mixed>  $opts  from options()
     * @return array<string, mixed>
     */
    public function balanceSheet(string $to, array $opts): array
    {
        $this->o = $opts;
        $miracle = $opts['format'] === 'miracle';
        $tb = $this->fa->trialBalance($to);
        $fyStart = $this->fa->fyStartFor($to);
        $pl = $this->fa->profitAndLoss($fyStart, $to);
        $np = Money::of($pl['net_profit']);
        $closing = Money::of($pl['closing_stock']);
        $plId = (int) Ledger::query()->where('system_key', SystemLedger::ProfitLoss->value)->value('id');

        $balances = $tb['ledgers'];
        $plBal = $balances[$plId] ?? BigDecimal::zero();
        $plBlock = null;
        $capitalShares = $miracle && $opts['profit_to_capital'] ? $this->capitalShares() : [];
        if ($miracle) {
            // Miracle: earlier years' profit stays in the P&L A/c ledger (under Capital); this year's profit
            // goes into the capital ledgers by share, or shows as its own Net Profit block.
            foreach (self::split($np, $capitalShares) as $id => $amt) {
                $balances[$id] = ($balances[$id] ?? BigDecimal::zero())->minus($amt);
            }
            if ($capitalShares === [] && ! $np->isZero()) {
                $plBlock = self::block($np->isNegative() ? 'Net Loss' : 'Net Profit', $np, 'result');
                $plBlock['signed'] = $np->negated();
            }
        } else {
            unset($balances[$plId]);
            $entries = $this->fa->entrySums($fyStart, $to)[$plId] ?? BigDecimal::zero();
            $total = $plBal->negated()->plus($np); // credit-positive
            $openingCr = $plBal->minus($entries)->negated();
            $lines = [
                self::line('Opening Balance', $openingCr->isZero() ? null : $openingCr),
                self::line('Current Period', $np->isZero() ? null : $np),
                self::line('Less: Transferred', $entries->isZero() ? null : $entries),
            ];
            $plBlock = self::block('Profit & Loss A/c', $total, 'result', $opts['detail'] === 'condensed' ? [] : $lines);
            $plBlock['signed'] = $total->negated();
        }
        $this->load($balances);

        $left = [];
        $right = [];
        $place = function (array $b) use (&$left, &$right): void {
            // signed: + = Dr → Assets (right); − = Cr → Liabilities (left).
            $signed = $b['signed'];
            $natural = $b['nature'] ?? 'liability';
            $onAssets = $signed->isZero() ? $natural === 'asset' : $signed->isPositive();
            $b = self::orient($b, $onAssets ? 1 : -1);
            if ($onAssets) {
                $right[] = $b;
            } else {
                $left[] = $b;
            }
        };
        foreach ($this->groups->whereNull('parent_id')->filter(fn ($g) => $g->nature->isBalanceSheet())->sortBy('sort') as $g) {
            $stock = $g->system_key === 'current_assets' ? $closing : null;
            foreach ($miracle ? $this->miracleBlocks($g, 1, $stock) : [$this->tallyBlock($g, 1, $stock)] as $b) {
                if ($b !== null) {
                    $b['nature'] = $g->nature->value;
                    $place($b);
                }
            }
        }
        if ($plBlock !== null) {
            $plBlock['nature'] = 'liability';
            $place($plBlock);
        }

        $sumL = Money::sum(array_map(fn ($b) => $b['amount_raw'], $left));
        $sumR = Money::sum(array_map(fn ($b) => $b['amount_raw'], $right));
        $diff = $sumR->minus($sumL);
        if (! $diff->isZero()) {
            $d = self::block('Difference in opening balances', $diff->abs(), 'difference');
            if ($diff->isPositive()) {
                $left[] = $d;
            } else {
                $right[] = $d;
            }
        }

        $label = $miracle
            ? 'From '.CarbonImmutable::parse($fyStart)->format('d/m/Y').' To '.CarbonImmutable::parse($to)->format('d/m/Y')
            : 'as at '.CarbonImmutable::parse($to)->format('j-M-y');

        return $this->wrap('bs', [$this->section(null, $left, $right)], $miracle ? ['Liability Particulars', 'Asset Particulars'] : ['Liabilities', 'Assets'], $label);
    }

    public static function periodLabel(string $from, string $to, string $format): string
    {
        return $format === 'miracle'
            ? 'From '.CarbonImmutable::parse($from)->format('d/m/Y').' To '.CarbonImmutable::parse($to)->format('d/m/Y')
            : CarbonImmutable::parse($from)->format('j-M-y').' to '.CarbonImmutable::parse($to)->format('j-M-y');
    }

    /**
     * Flat rows (side, particulars, amount) for the API's `data`, older clients and searches.
     *
     * @param  array<string, mixed>  $st
     * @return list<array<string, mixed>>
     */
    public static function flatten(array $st): array
    {
        $rows = [];
        foreach ($st['sections'] as $s) {
            foreach (['left', 'right'] as $side) {
                foreach ($s[$side] as $b) {
                    $rows[] = ['side' => $st[$side.'_title'], 'section' => $s['title'], 'name' => $b['name'], 'amount' => $b['amount'], 'kind' => in_array($b['kind'], ['result', 'carry', 'difference'], true) ? 'result' : 'group', 'level' => 0];
                    foreach ($b['lines'] as $ln) {
                        $rows[] = ['side' => $st[$side.'_title'], 'section' => $s['title'], 'name' => $ln['name'], 'amount' => $ln['amount'], 'kind' => 'line', 'level' => 1 + $ln['level'], 'ledger_id' => $ln['ledger_id'] ?? null];
                    }
                }
            }
        }

        return $rows;
    }

    // ---------------------------------------------------------------- building

    /** @param array<int, BigDecimal> $balances ledger id => signed (+Dr) balance */
    private function load(array $balances): void
    {
        $this->groups = AccountGroup::query()->orderBy('sort')->orderBy('name')->get()->keyBy('id');
        $this->children = [];
        foreach ($this->groups as $g) {
            if ($g->parent_id !== null) {
                $this->children[$g->parent_id][] = $g->id;
            }
        }
        $this->ledgersIn = [];
        $names = Ledger::withTrashed()->whereIn('id', array_keys($balances))->orderBy('name')->get(['id', 'name', 'group_id', 'deleted_at']);
        foreach ($names as $l) {
            $bal = $balances[$l->id];
            if ($bal->isZero() && (! $this->o['show_zero'] || $l->deleted_at !== null)) {
                continue;
            }
            $this->ledgersIn[$l->group_id][] = ['id' => $l->id, 'name' => $l->name, 'bal' => $bal];
        }
    }

    private function total(int $groupId): BigDecimal
    {
        $sum = Money::sum(array_column($this->ledgersIn[$groupId] ?? [], 'bal'));
        foreach ($this->children[$groupId] ?? [] as $c) {
            $sum = $sum->plus($this->total($c));
        }

        return $sum;
    }

    private function hasContent(int $groupId): bool
    {
        if (! empty($this->ledgersIn[$groupId])) {
            return true;
        }
        foreach ($this->children[$groupId] ?? [] as $c) {
            if ($this->hasContent($c)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tally: one block per primary group. Shown even when empty (as Tally does), except groups the
     * user made that hold nothing. $sign: −1 turns credit balances positive (income).
     *
     * @return array<string, mixed>|null
     */
    private function tallyBlock(AccountGroup $g, int $sign, ?BigDecimal $stock = null): ?array
    {
        $signed = $this->total($g->id)->plus($stock ?? BigDecimal::zero());
        if ($g->system_key === null && ! $this->hasContent($g->id) && ($stock === null || $stock->isZero()) && ! $this->o['show_zero']) {
            return null;
        }
        $lines = [];
        if ($this->o['detail'] === 'detailed') {
            if ($stock !== null && (! $stock->isZero() || $this->o['show_zero'])) {
                $lines[] = self::line('Closing Stock', $stock->multipliedBy($sign)) + ['level' => 0];
            }
            $lines = [...$lines, ...$this->tallyLines($g->id, $sign, 0)];
        }
        $b = self::block($g->name, $signed->multipliedBy($sign), 'group', $lines);
        $b['group_id'] = $g->id;
        $b['signed'] = $signed;

        return $b;
    }

    /** @return list<array<string, mixed>> */
    private function tallyLines(int $groupId, int $sign, int $level): array
    {
        $out = [];
        foreach ($this->children[$groupId] ?? [] as $c) {
            if (! $this->hasContent($c)) {
                continue;
            }
            $out[] = self::line($this->groups[$c]->name, $this->total($c)->multipliedBy($sign)) + ['level' => $level, 'group_id' => $c, 'is_group' => true];
            if ($this->o['expand']) {
                $out = [...$out, ...$this->tallyLines($c, $sign, $level + 1)];
            }
        }
        foreach ($this->ledgersIn[$groupId] ?? [] as $l) {
            $out[] = self::line($l['name'], $l['bal']->multipliedBy($sign)) + ['level' => $level, 'ledger_id' => $l['id']];
        }

        return $out;
    }

    /**
     * Miracle: one block per group that holds ledgers (the ledger's own group), in chart order.
     * Condensed: one block per primary group, total only.
     *
     * @return list<array<string, mixed>>
     */
    private function miracleBlocks(AccountGroup $g, int $sign, ?BigDecimal $stock = null): array
    {
        if ($this->o['detail'] === 'condensed') {
            $signed = $this->total($g->id)->plus($stock ?? BigDecimal::zero());
            if ($signed->isZero() && ! $this->o['show_zero']) {
                return [];
            }
            $b = self::block($g->name, $signed->multipliedBy($sign), 'group');

            return [$b + ['group_id' => $g->id, 'signed' => $signed]];
        }
        $out = [];
        $walk = function (int $id) use (&$walk, &$out, $sign): void {
            $ledgers = $this->ledgersIn[$id] ?? [];
            if ($ledgers !== []) {
                $signed = Money::sum(array_column($ledgers, 'bal'));
                $lines = array_map(fn ($l) => self::line($l['name'], $l['bal']->multipliedBy($sign)) + ['level' => 0, 'ledger_id' => $l['id']], $ledgers);
                $out[] = self::block($this->groups[$id]->name, $signed->multipliedBy($sign), 'group', $lines) + ['group_id' => $id, 'signed' => $signed];
            }
            foreach ($this->children[$id] ?? [] as $c) {
                $walk($c);
            }
        };
        $walk($g->id);
        if ($stock !== null && (! $stock->isZero() || $this->o['show_zero'])) {
            $out[] = self::block('Closing Stock', $stock->multipliedBy($sign), 'stock', [self::line('Closing Stock', $stock->multipliedBy($sign)) + ['level' => 0]]) + ['signed' => $stock];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function netBlock(BigDecimal $np, bool $miracle): array
    {
        $loss = $np->isNegative();
        $name = $miracle ? ($loss ? 'Net Loss' : 'Net Profit') : ($loss ? 'Nett Loss' : 'Nett Profit');
        $lines = [];
        if ($miracle && $this->o['profit_to_capital'] && ! $np->isZero()) {
            $shares = $this->capitalShares();
            if ($shares !== []) {
                $lines[] = self::line('Transfer To Capital A/c', null) + ['level' => 0];
                $names = Ledger::query()->whereIn('id', array_keys($shares))->pluck('name', 'id');
                foreach (self::split($np->abs(), $shares) as $id => $amt) {
                    $lines[] = self::line($names[$id].' (Capital Share '.Money::str($shares[$id]).' %)', $amt) + ['level' => 1, 'ledger_id' => $id];
                }
            }
        }
        $b = self::block($name, $np->abs(), 'result', $lines);
        if ($miracle) {
            $b['total_label'] = $loss ? '(Total Net Loss)' : '(Total Net Profit)';
        }

        return $b;
    }

    /**
     * Capital ledgers (Capital Account and its sub-groups, not P&L A/c) and their equal share of profit.
     *
     * @return array<int, BigDecimal> ledger id => share %
     */
    private function capitalShares(): array
    {
        $groups = AccountGroup::query()->get(['id', 'parent_id', 'system_key'])->keyBy('id');
        $capital = $groups->firstWhere('system_key', 'capital');
        if ($capital === null) {
            return [];
        }
        $ids = [$capital->id];
        foreach ($groups as $g) {
            $p = $g->parent_id;
            $guard = 0;
            while ($p !== null && $guard++ < 50) {
                if ($p === $capital->id) {
                    $ids[] = $g->id;
                    break;
                }
                $p = $groups[$p]->parent_id ?? null;
            }
        }
        $ledgers = Ledger::query()->whereIn('group_id', $ids)->where(fn ($q) => $q->whereNull('system_key')->orWhere('system_key', '!=', SystemLedger::ProfitLoss->value))
            ->orderBy('name')->pluck('id')->all();
        if ($ledgers === []) {
            return [];
        }
        $share = BigDecimal::of(100)->dividedBy(count($ledgers), 4, RoundingMode::HalfUp);

        return array_fill_keys($ledgers, $share);
    }

    /**
     * Splits an amount by share %, the last ledger taking the rounding so the parts add up exactly.
     *
     * @param  array<int, BigDecimal>  $shares
     * @return array<int, BigDecimal>
     */
    public static function split(BigDecimal $amount, array $shares): array
    {
        $out = [];
        $left = $amount;
        $ids = array_keys($shares);
        foreach ($ids as $i => $id) {
            $part = $i === count($ids) - 1 ? $left : $amount->multipliedBy($shares[$id])->dividedBy(100, 2, RoundingMode::HalfUp);
            $out[$id] = $part;
            $left = $left->minus($part);
        }

        return $out;
    }

    // ---------------------------------------------------------------- shaping

    /** @param list<array<string, mixed>> $lines @return array<string, mixed> */
    private static function block(string $name, ?BigDecimal $amount, string $kind, array $lines = []): array
    {
        return ['name' => $name, 'amount_raw' => $amount ?? BigDecimal::zero(), 'kind' => $kind, 'lines' => $lines, 'signed' => $amount ?? BigDecimal::zero()];
    }

    /** @return array<string, mixed> */
    private static function line(string $name, ?BigDecimal $amount): array
    {
        return ['name' => $name, 'amount_raw' => $amount, 'level' => 0];
    }

    /** Balance-sheet blocks: amounts positive on their side, ledgers against the side negative. @param array<string, mixed> $b @return array<string, mixed> */
    private static function orient(array $b, int $sign): array
    {
        if ($b['kind'] === 'result') {
            // P&L A/c block is built credit-positive already.
            if ($sign === 1) {
                $b['amount_raw'] = $b['amount_raw']->negated();
                foreach ($b['lines'] as &$ln) {
                    $ln['amount_raw'] = $ln['amount_raw']?->negated();
                }
            }

            return $b;
        }
        $b['amount_raw'] = $b['signed']->multipliedBy($sign);
        foreach ($b['lines'] as &$ln) {
            $ln['amount_raw'] = $ln['amount_raw']?->multipliedBy($sign);
        }

        return $b;
    }

    /**
     * @param  list<array<string, mixed>>  $left
     * @param  list<array<string, mixed>>  $right
     * @return array<string, mixed>
     */
    private function section(?string $title, array $left, array $right): array
    {
        $tl = Money::sum(array_map(fn ($b) => $b['amount_raw'], $left));
        $tr = Money::sum(array_map(fn ($b) => $b['amount_raw'], $right));

        return ['title' => $title, 'left' => $this->finish($left, $tl), 'right' => $this->finish($right, $tr), 'left_total' => $this->amt($tl), 'right_total' => $this->amt($tr)];
    }

    /** @param list<array<string, mixed>> $blocks @return list<array<string, mixed>> */
    private function finish(array $blocks, BigDecimal $total): array
    {
        $pct = fn (?BigDecimal $v) => $this->o['percent'] && $v !== null && ! $total->isZero()
            ? Money::str($v->multipliedBy(100)->dividedBy($total, 2, RoundingMode::HalfUp)) : null;
        $out = [];
        foreach ($blocks as $b) {
            $lines = [];
            foreach ($b['lines'] as $ln) {
                $lines[] = array_filter([
                    'name' => $ln['name'], 'amount' => $ln['amount_raw'] === null ? null : $this->amt($ln['amount_raw']),
                    'percent' => $pct($ln['amount_raw']), 'level' => $ln['level'] ?? 0,
                    'ledger_id' => $ln['ledger_id'] ?? null, 'group_id' => $ln['group_id'] ?? null, 'is_group' => $ln['is_group'] ?? null,
                ], fn ($v) => $v !== null) + ['amount' => null];
            }
            $out[] = array_filter([
                'name' => $b['name'], 'kind' => $b['kind'], 'amount' => $b['kind'] === 'group' && $b['amount_raw']->isZero() && $b['lines'] === [] ? null : $this->amt($b['amount_raw']),
                'percent' => $pct($b['amount_raw']), 'group_id' => $b['group_id'] ?? null, 'total_label' => $b['total_label'] ?? null,
            ], fn ($v) => $v !== null) + ['amount' => null, 'lines' => $lines];
        }

        return $out;
    }

    private function amt(BigDecimal $v): string
    {
        $div = self::SCALES[$this->o['scale']];

        return Money::str($div === 1 ? $v : $v->dividedBy($div, 2, RoundingMode::HalfUp));
    }

    /** @param list<array<string, mixed>> $sections @param array{0: string, 1: string} $titles @return array<string, mixed> */
    private function wrap(string $kind, array $sections, array $titles, string $amountLabel): array
    {
        $scaleLabel = ['none' => null, 'thousands' => '₹ in thousands', 'lakhs' => '₹ in lakhs', 'crores' => '₹ in crores'][$this->o['scale']];

        return [
            'kind' => $kind, 'format' => $this->o['format'], 'options' => $this->o,
            'left_title' => $titles[0], 'right_title' => $titles[1], 'amount_label' => $amountLabel, 'scale_label' => $scaleLabel,
            'sections' => $sections,
        ];
    }
}
