<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Models\AccountGroup;
use App\Models\FinancialYear;
use App\Models\Ledger;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * Base for all reports (modules 16, 17). One class feeds web table, API JSON, PDF and XLSX.
 * run() returns [rows, meta] where meta = {title, columns, totals, summary, row_count, filters}.
 * summary = headline tiles built from totals (ReportSummary); the first tile is the main figure.
 */
abstract class Report
{
    abstract public function key(): string;

    abstract public function title(): string;

    /** @return list<array{key: string, label: string, type: string, print_only?: bool}> type: text|date|money|qty|int */
    abstract public function columns(array $filters): array;

    /**
     * @param  array<string, mixed>  $filters
     * @return array{0: list<array<string, mixed>>, 1: array<string, mixed>}
     */
    public function run(array $filters): array
    {
        $f = $this->normalize($filters);
        [$rows, $totals] = $this->rows($f);
        $columns = $this->columns($f);

        return [$rows, [
            'title' => $this->title(),
            'columns' => $columns,
            'totals' => $totals,
            'summary' => ReportSummary::build($columns, $totals),
            'row_count' => count($rows),
            'filters' => $f,
            'filter_labels' => self::filterLabels($f),
        ]];
    }

    /**
     * Names of the party / ledger / product / category / group the report is filtered by, so
     * the screen, PDF, print and Excel can say whose report it is. Lookups are company-scoped.
     *
     * @param  array<string, mixed>  $f
     * @return list<array{label: string, value: string}>
     */
    public static function filterLabels(array $f): array
    {
        $map = [
            'party_id' => ['Party', Ledger::class],
            'ledger_id' => ['Ledger', Ledger::class],
            'product_id' => ['Product', Product::class],
            'category_id' => ['Category', ProductCategory::class],
            'group_id' => ['Group', AccountGroup::class],
        ];
        $out = [];
        foreach ($map as $key => [$label, $model]) {
            if (empty($f[$key])) {
                continue;
            }
            $name = $model::query()->whereKey((int) $f[$key])->value('name');
            if (is_string($name) && $name !== '') {
                $out[] = ['label' => $label, 'value' => $name];
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $f
     * @return array{0: list<array<string, mixed>>, 1: array<string, mixed>}
     */
    abstract protected function rows(array $f): array;

    /** Resolves from/to from explicit dates, ?fy=2026-27, or the current FY. @param array<string, mixed> $filters @return array<string, mixed> */
    protected function normalize(array $filters): array
    {
        $fy = null;
        if (! empty($filters['fy'])) {
            $fy = FinancialYear::query()->where('label', $filters['fy'])->first();
        } elseif (! empty($filters['financial_year_id'])) {
            $fy = FinancialYear::query()->find($filters['financial_year_id']);
        }
        $today = CarbonImmutable::now()->toDateString();
        $fy ??= FinancialYear::query()->where('start_date', '<=', $filters['to'] ?? $today)->where('end_date', '>=', $filters['to'] ?? $today)->first()
            ?? FinancialYear::query()->orderByDesc('start_date')->first();

        $filters['from'] = ! empty($filters['from']) ? CarbonImmutable::parse($filters['from'])->toDateString() : $fy?->start_date->toDateString();
        $filters['to'] = ! empty($filters['to']) ? CarbonImmutable::parse($filters['to'])->toDateString() : $fy?->end_date->toDateString();
        $filters['fy'] = $fy?->label;
        // "date" (Date-wise) is the app's name for the plain voucher-wise list.
        if (($filters['group_by'] ?? null) === 'date' || ($filters['group_by'] ?? null) === '') {
            $filters['group_by'] = 'none';
        }

        return $filters;
    }

    /** @param iterable<mixed> $values */
    protected static function sum(iterable $values): string
    {
        return Money::str(Money::sum($values));
    }

    /** @param list<array<string, mixed>> $rows @param list<string> $keys @return array<string, string> */
    protected static function totalsOf(array $rows, array $keys, int $scale = 2): array
    {
        $out = [];
        foreach ($keys as $k) {
            $out[$k] = Money::str(Money::sum(array_column($rows, $k)), $scale);
        }

        return $out;
    }

    protected static function money(BigDecimal|string|null $v): string
    {
        return Money::str($v);
    }
}
