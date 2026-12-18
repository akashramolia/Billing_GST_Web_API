<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Domain\Exceptions\DomainException;
use App\Domain\Reports\FinalStatement;
use App\Domain\Reports\ReportRegistry;
use App\Filament\App\Support\VoucherLinks;
use App\Filament\App\Support\WorkingYear;
use App\Models\AccountGroup;
use App\Models\Ledger;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Voucher;
use App\Support\Money;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Url;
use Throwable;
use UnitEnum;

/** All 35 reports (modules 16, 17) on one page; same Report classes as the API. */
class Reports extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.app.pages.reports';

    #[Url]
    public ?string $report = 'sales-register';

    #[Url]
    public ?string $from = null;

    #[Url]
    public ?string $to = null;

    #[Url]
    public ?int $ledger_id = null;

    #[Url]
    public ?int $party_id = null;

    #[Url]
    public ?int $product_id = null;

    #[Url]
    public ?int $category_id = null;

    #[Url]
    public ?string $group_by = null;

    #[Url]
    public ?int $group_id = null;

    /** P&L / Balance Sheet: Tally or Miracle format and its options (T-140). */
    #[Url]
    public ?string $st_style = null;

    #[Url]
    public ?string $st_detail = null;

    #[Url]
    public ?string $st_layout = null;

    #[Url]
    public ?string $st_scale = null;

    #[Url]
    public bool $st_expand = false;

    #[Url]
    public bool $st_percent = false;

    #[Url]
    public bool $st_show_zero = false;

    /** Miracle: this year's profit goes into the capital ledgers. */
    #[Url]
    public bool $st_profit_to_capital = true;

    /** Trading part with Gross Profit (Tally default on, Miracle default off). */
    #[Url]
    public bool $st_gross_profit = true;

    /** Reports drawn as a Tally / Miracle T statement. */
    public const STATEMENTS = ['profit-loss', 'pl-summary', 'balance-sheet'];

    /** Column to sort by (flat reports only) and direction. */
    #[Url]
    public ?string $sort = null;

    #[Url]
    public string $dir = 'desc';

    /** Quick search over the text columns. */
    public string $search = '';

    /** Reports whose rows are vouchers (row `id` is a voucher id). */
    private const VOUCHER_ROWS = ['sales-register', 'purchase-register', 'day-book', 'voucher-register', 'journal-register', 'payment-register', 'receipt-register', 'credit-note-register', 'debit-note-register'];

    /** Report groups for the picker. @var array<string, list<string>> */
    private const GROUPS = [
        'Sales & purchase' => ['sales-register', 'sales-register-customer', 'sales-register-product', 'sales-summary-monthly', 'purchase-register', 'gst-rate-wise', 'gst-output', 'gst-input', 'hsn-summary'],
        'Stock' => ['stock-current', 'stock-register', 'quantity-product', 'quantity-monthly', 'quantity-category', 'quantity-total'],
        'Outstanding' => ['outstanding-customer', 'outstanding-supplier', 'receivables', 'payables', 'bill-wise'],
        'Books' => ['day-book', 'cash-book', 'bank-book', 'ledger', 'voucher-register', 'journal-register', 'payment-register', 'receipt-register', 'credit-note-register', 'debit-note-register'],
        'Final accounts' => ['trial-balance', 'group-summary', 'profit-loss', 'pl-summary', 'balance-sheet'],
    ];

    /** The report's own title block replaces the page heading. */
    public function getHeading(): ?string
    {
        return null;
    }

    public function getTitle(): string
    {
        return ReportRegistry::catalogue()[$this->reportKey()] ?? 'Reports';
    }

    public function form(Schema $schema): Schema
    {
        $catalogue = ReportRegistry::catalogue();
        $options = [];
        foreach (self::GROUPS as $group => $keys) {
            foreach ($keys as $k) {
                if (isset($catalogue[$k])) {
                    $options[$group][$k] = $catalogue[$k];
                    unset($catalogue[$k]);
                }
            }
        }
        if ($catalogue !== []) {
            $options['Other'] = $catalogue;
        }

        return $schema->components([
            Grid::make(6)->schema([
                Select::make('report')->options($options)->required()->live()->searchable()->columnSpan(2),
                DatePicker::make('from')->native(false)->displayFormat('d-m-Y')->live(),
                DatePicker::make('to')->native(false)->displayFormat('d-m-Y')->live(),
                Select::make('ledger_id')->label('Ledger')->searchable()->live()
                    ->options(fn () => Ledger::query()->orderBy('name')->pluck('name', 'id'))
                    ->visible(fn ($get) => in_array($get('report'), ['ledger', 'cash-book', 'bank-book'], true)),
                Select::make('party_id')->label('Party')->searchable()->live()
                    ->options(fn () => Ledger::query()->whereNotNull('party_type')->orderBy('name')->pluck('name', 'id'))
                    ->visible(fn ($get) => in_array($get('report'), ['sales-register', 'purchase-register', 'bill-wise', 'sales-register-product'], true)),
                Select::make('product_id')->label('Product')->searchable()->live()
                    ->options(fn () => Product::query()->orderBy('name')->pluck('name', 'id'))
                    ->visible(fn ($get) => in_array($get('report'), ['stock-register', 'sales-register-customer'], true)),
                Select::make('category_id')->label('Category')->live()
                    ->options(fn () => ProductCategory::query()->orderBy('name')->pluck('name', 'id'))
                    ->visible(fn ($get) => in_array($get('report'), ['stock-current', 'quantity-product'], true)),
                Select::make('group_id')->label('Group')->searchable()->live()
                    ->options(fn () => AccountGroup::query()->orderBy('name')->pluck('name', 'id'))
                    ->visible(fn ($get) => $get('report') === 'group-summary'),
                Select::make('st_style')->label('Format')->live()->placeholder('Tally format')
                    ->options(FinalStatement::FORMATS)
                    ->visible(fn ($get) => in_array($get('report'), self::STATEMENTS, true)),
                Select::make('st_detail')->label('View')->live()->placeholder('Detailed')
                    ->options(['detailed' => 'Detailed', 'condensed' => 'Condensed'])
                    ->visible(fn ($get) => in_array($get('report'), ['profit-loss', 'balance-sheet'], true)),
                Select::make('st_layout')->label('Layout')->live()->placeholder('Horizontal (T)')
                    ->options(['horizontal' => 'Horizontal (T)', 'vertical' => 'Vertical'])
                    ->visible(fn ($get) => in_array($get('report'), self::STATEMENTS, true)),
                Select::make('st_scale')->label('Amounts in')->live()->placeholder('Rupees')
                    ->options(['none' => 'Rupees', 'thousands' => 'Thousands', 'lakhs' => 'Lakhs', 'crores' => 'Crores'])
                    ->visible(fn ($get) => in_array($get('report'), self::STATEMENTS, true)),
                Grid::make(5)->columnSpanFull()->visible(fn ($get) => in_array($get('report'), self::STATEMENTS, true))->schema([
                    Toggle::make('st_expand')->label('Expand all levels')->live()
                        ->visible(fn ($get) => ($get('st_style') ?? 'tally') === 'tally' && $get('st_detail') !== 'condensed' && $get('report') !== 'pl-summary'),
                    Toggle::make('st_percent')->label('Show percentages')->live(),
                    Toggle::make('st_show_zero')->label('Show zero balances')->live(),
                    Toggle::make('st_gross_profit')->label('Show gross profit (trading)')->live()
                        ->visible(fn ($get) => $get('report') !== 'balance-sheet'),
                    Toggle::make('st_profit_to_capital')->label('Transfer profit to capital')->live()
                        ->visible(fn ($get) => $get('st_style') === 'miracle'),
                ]),
                Select::make('group_by')->label('Group by')->live()
                    ->options(['none' => 'Invoice', 'day' => 'Day', 'month' => 'Month', 'year' => 'Year', 'party' => 'Party'])
                    ->visible(fn ($get) => in_array($get('report'), ['sales-register', 'purchase-register'], true)),
            ]),
        ]);
    }

    /** @return array<string, mixed> */
    public function filters(): array
    {
        // With no dates picked, reports open in the panel's financial year (like the app's year picker).
        $year = $this->from || $this->to ? null : WorkingYear::id();

        return array_filter([
            'financial_year_id' => $year,
            'from' => $this->from ? substr($this->from, 0, 10) : null, 'to' => $this->to ? substr($this->to, 0, 10) : null,
            'ledger_id' => $this->ledger_id, 'party_id' => $this->party_id, 'product_id' => $this->product_id,
            'category_id' => $this->category_id, 'group_by' => $this->group_by, 'group_id' => $this->group_id,
        ] + (in_array($this->reportKey(), self::STATEMENTS, true) ? [
            'style' => $this->st_style, 'detail' => $this->st_detail, 'layout' => $this->st_layout, 'scale' => $this->st_scale,
            'expand' => $this->st_expand ? 1 : null, 'percent' => $this->st_percent ? 1 : null, 'show_zero' => $this->st_show_zero ? 1 : null,
            'profit_to_capital' => (int) $this->st_profit_to_capital, 'gross_profit' => (int) $this->st_gross_profit,
        ] : []), fn ($v) => $v !== null && $v !== '');
    }

    /** Ledger statement links for the T statement's ledger lines. @param array<string, mixed> $st @return array<int, string> */
    public function statementLinks(array $st): array
    {
        $out = [];
        foreach ($st['sections'] as $s) {
            foreach ([...$s['left'], ...$s['right']] as $b) {
                foreach ($b['lines'] as $ln) {
                    if (! empty($ln['ledger_id'])) {
                        $out[(int) $ln['ledger_id']] = self::getUrl(array_filter(['report' => 'ledger', 'ledger_id' => (int) $ln['ledger_id'], 'from' => $this->from, 'to' => $this->to]));
                    }
                }
            }
        }

        return $out;
    }

    /** Selected report, falling back to the sales register when the picker is cleared. */
    public function reportKey(): string
    {
        return $this->report !== null && $this->report !== '' ? $this->report : 'sales-register';
    }

    /** @return array{rows: list<array<string, mixed>>, meta: array<string, mixed>, error: ?string} */
    public function result(): array
    {
        try {
            [$rows, $meta] = ReportRegistry::make($this->reportKey())->run($this->filters());

            return ['rows' => $rows, 'meta' => $meta, 'error' => null];
        } catch (Throwable $e) {
            report($e);

            return ['rows' => [], 'meta' => ['title' => '', 'columns' => [], 'totals' => []], 'error' => $e instanceof DomainException ? $e->getMessage() : 'This report could not be run with these filters.'];
        }
    }

    /** Report groups for the breadcrumb. */
    public function sectionName(): string
    {
        foreach (self::GROUPS as $group => $keys) {
            if (in_array($this->reportKey(), $keys, true)) {
                return $group;
            }
        }

        return 'Other';
    }

    /** @return array<string, string> preset => label */
    public function presets(): array
    {
        return ['today' => 'Today', 'month' => 'This month', 'last_month' => 'Last month', 'quarter' => 'This quarter', 'fy' => 'This FY'];
    }

    public function preset(string $key): void
    {
        // Form fields are bound straight to these properties (no statePath), so this updates the pickers too.
        [$this->from, $this->to] = self::presetRange($key);
    }

    /** Preset that matches the current dates, for the highlighted chip. */
    public function activePreset(): ?string
    {
        $current = [$this->from ? substr($this->from, 0, 10) : null, $this->to ? substr($this->to, 0, 10) : null];
        foreach (array_keys($this->presets()) as $key) {
            if (self::presetRange($key) === $current) {
                return $key;
            }
        }

        return null;
    }

    /** @return array{0: ?string, 1: ?string} from/to; This FY clears both so the working year applies. */
    private static function presetRange(string $key): array
    {
        $today = CarbonImmutable::today();
        $range = match ($key) {
            'today' => [$today, $today],
            'month' => [$today->startOfMonth(), $today],
            'last_month' => [$today->subMonthNoOverflow()->startOfMonth(), $today->subMonthNoOverflow()->endOfMonth()],
            'quarter' => [$today->startOfQuarter(), $today],
            default => [null, null],
        };

        return [$range[0]?->toDateString(), $range[1]?->toDateString()];
    }

    /** A new format starts from its own defaults for the format-specific switches. */
    public function updatedStStyle(): void
    {
        $this->st_profit_to_capital = true;
        $this->st_gross_profit = $this->st_style !== 'miracle';
        $this->st_expand = false;
    }

    public function updatedReport(): void
    {
        $this->sort = null;
        $this->search = '';
    }

    public function sortBy(string $key): void
    {
        $this->dir = $this->sort === $key && $this->dir === 'desc' ? 'asc' : 'desc';
        $this->sort = $key;
    }

    /** Flat lists can be sorted; grouped reports (TB, P&L, BS) and running-balance books keep their order. @param list<array<string, mixed>> $rows @param array<string, mixed> $meta */
    public function sortable(array $rows, array $meta): bool
    {
        foreach ($meta['columns'] as $c) {
            if ($c['key'] === 'balance' && $c['type'] !== 'money') {
                return false;
            }
        }
        foreach (array_slice($rows, 0, 50) as $r) {
            if (isset($r['level']) || isset($r['kind']) || isset($r['section'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Rows after search and sort, with totals for what is shown.
     *
     * @param  array{rows: list<array<string, mixed>>, meta: array<string, mixed>, error: ?string}  $r
     * @return array{rows: list<array<string, mixed>>, totals: array<string, mixed>, filtered: bool}
     */
    public function view(array $r): array
    {
        $rows = $r['rows'];
        $meta = $r['meta'];
        $totals = $meta['totals'] ?? [];
        $filtered = false;
        $q = mb_strtolower(trim($this->search));
        if ($q !== '') {
            $textKeys = array_column(array_filter($meta['columns'], fn ($c) => in_array($c['type'], ['text', 'date'], true)), 'key');
            $rows = array_values(array_filter($rows, function ($row) use ($textKeys, $q) {
                foreach ($textKeys as $k) {
                    if (is_scalar($row[$k] ?? null) && str_contains(mb_strtolower((string) $row[$k]), $q)) {
                        return true;
                    }
                }

                return false;
            }));
            $filtered = true;
            foreach ($meta['columns'] as $c) {
                if (isset($totals[$c['key']]) && is_scalar($totals[$c['key']]) && in_array($c['type'], ['money', 'qty', 'int'], true)) {
                    $sum = Money::sum(array_map(fn ($row) => is_numeric($row[$c['key']] ?? null) ? (string) $row[$c['key']] : null, $rows));
                    $totals[$c['key']] = $c['type'] === 'int' ? (string) $sum->toScale(0) : Money::str($sum, $c['type'] === 'qty' ? 3 : 2);
                }
            }
        }
        $types = array_column($meta['columns'], 'type', 'key');
        if ($this->sort !== null && isset($types[$this->sort]) && $this->sortable($rows, $meta)) {
            $key = $this->sort;
            $numeric = in_array($types[$key], ['money', 'qty', 'int'], true);
            usort($rows, function ($a, $b) use ($key, $numeric) {
                $x = $a[$key] ?? null;
                $y = $b[$key] ?? null;
                $cmp = $numeric ? Money::of(is_numeric($x) ? (string) $x : '0')->compareTo(Money::of(is_numeric($y) ? (string) $y : '0')) : strnatcasecmp((string) $x, (string) $y);

                return $this->dir === 'asc' ? $cmp : -$cmp;
            });
        }

        return ['rows' => $rows, 'totals' => $totals, 'filtered' => $filtered];
    }

    /** Where a row opens: its voucher, else its ledger statement. @param list<array<string, mixed>> $rows @return array<int, string> row index => url */
    public function links(array $rows): array
    {
        $key = $this->reportKey();
        $voucherIds = [];
        foreach ($rows as $i => $row) {
            $vid = $row['voucher_id'] ?? (in_array($key, self::VOUCHER_ROWS, true) ? ($row['id'] ?? null) : null);
            if (is_numeric($vid)) {
                $voucherIds[$i] = (int) $vid;
            }
        }
        $vouchers = $voucherIds === [] ? collect() : Voucher::query()->whereIn('id', array_unique($voucherIds))->get(['id', 'company_id', 'voucher_type'])->keyBy('id');
        $out = [];
        foreach ($rows as $i => $row) {
            if (isset($voucherIds[$i]) && $vouchers->has($voucherIds[$i])) {
                $out[$i] = VoucherLinks::edit($vouchers->get($voucherIds[$i]));

                continue;
            }
            $ledgerId = $row['ledger_id'] ?? (($row['kind'] ?? null) === 'ledger' ? ($row['id'] ?? null) : null);
            if (is_numeric($ledgerId) && $key !== 'ledger') {
                $out[$i] = self::getUrl(array_filter(['report' => 'ledger', 'ledger_id' => (int) $ledgerId, 'from' => $this->from, 'to' => $this->to]));
            }
        }

        return $out;
    }

    /** @param bool $inline open the PDF in the browser (Print) instead of downloading it */
    public function exportUrl(string $format, bool $inline = false): string
    {
        return route('filament.app.report.export', array_merge(['tenant' => Filament::getTenant(), 'key' => $this->reportKey(), 'format' => $format], $this->filters(), $inline ? ['inline' => 1] : []));
    }
}
