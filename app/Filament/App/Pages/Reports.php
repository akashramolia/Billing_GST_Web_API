<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Domain\Access\Access;
use App\Domain\Access\Permissions;
use App\Domain\BankStatements\BankStatementService;
use App\Domain\Exceptions\DomainException;
use App\Domain\Gst\Returns\Gstr1;
use App\Domain\Gst\Returns\ReturnPeriod;
use App\Domain\Reports\FinalStatement;
use App\Domain\Reports\GstStatementReport;
use App\Domain\Reports\ReportRegistry;
use App\Filament\App\Support\DateInput;
use App\Filament\App\Support\LimitedPage;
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

/** Reports (modules 16, 17); same Report classes as the API. The menu shows one page per section (subclasses). */
class Reports extends Page implements HasForms
{
    use InteractsWithForms;
    use LimitedPage;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.app.pages.reports';

    #[Url]
    public ?string $report = null;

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

    /** P&L / Balance Sheet: Tally or Miracle format and its options (T-142). */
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

    /** GST returns cover a return month instead of two dates (module 27). */
    #[Url]
    public ?string $return_month = null;

    #[Url]
    public ?string $return_type = null;

    #[Url]
    public ?string $return_table = null;

    #[Url]
    public ?string $match = null;

    public const RETURNS = ['gstr-1', 'gstr-3b', 'gstr-2a', 'gstr-2b'];

    /** Column to sort by (flat reports only) and direction. */
    #[Url]
    public ?string $sort = null;

    #[Url]
    public string $dir = 'desc';

    /** Quick search over the text columns. */
    public string $search = '';

    /** Reports whose rows are vouchers (row `id` is a voucher id). */
    private const VOUCHER_ROWS = ['sales-register', 'purchase-register', 'day-book', 'voucher-register', 'journal-register', 'payment-register', 'receipt-register', 'credit-note-register', 'debit-note-register', 'gst-itc-register', 'gst-output-register', 'eway-bill-register', 'e-invoice-register'];

    /**
     * Report pages of the menu (Akash 24 Dec), each with its reports in small groups shown as chips. A report can be
     * on two pages (product-wise sales is a register and an admin report); link() opens the first. The API's
     * `receivables` and `payables` are the customer and supplier outstanding reports and `gst-output` is the
     * rate-wise report, so they are not repeated here.
     *
     * @var array<string, array{menu: string, label: string, groups: array<string, list<string>>}>
     */
    public const SECTIONS = [
        'registers' => ['menu' => 'Reports', 'label' => 'Registers', 'groups' => [
            'Sales' => ['sales-register', 'sales-register-product'],
            'Purchase' => ['purchase-register', 'purchase-register-product'],
            'Books' => ['cash-book', 'bank-book', 'day-book'],
            'Vouchers' => ['journal-register', 'receipt-register', 'payment-register', 'credit-note-register', 'debit-note-register', 'voucher-register'],
        ]],
        'ledgers' => ['menu' => 'Reports', 'label' => 'Ledgers', 'groups' => [
            'Ledgers' => ['ledger', 'group-summary'],
        ]],
        'stock' => ['menu' => 'Reports', 'label' => 'Stock report', 'groups' => [
            'Stock' => ['stock-category-register', 'stock-current', 'stock-register', 'hsn-summary'],
            'Quantity sold' => ['quantity-product', 'quantity-monthly', 'quantity-category', 'quantity-total'],
        ]],
        'admin' => ['menu' => 'Admin report', 'label' => 'Admin report', 'groups' => [
            'Sales' => ['sales-register-customer', 'sales-register-product', 'sales-summary-monthly', 'sales-register-salesman'],
            'Purchase' => ['purchase-register-supplier', 'purchase-register-product', 'purchase-summary-monthly'],
            'Outstanding' => ['outstanding-customer', 'outstanding-supplier', 'bill-wise'],
        ]],
        'gst' => ['menu' => 'GST utility', 'label' => 'GST utility', 'groups' => [
            'GST returns' => ['gstr-1', 'gstr-3b', 'gstr-2a', 'gstr-2b'],
            'GST registers' => ['gst-itc-register', 'gst-output-register'],
            'Rate-wise' => ['gst-rate-wise', 'gst-input'],
        ]],
        'portal' => ['menu' => 'Billing', 'label' => 'E-way bill and e-invoice', 'groups' => [
            'Registers' => ['eway-bill-register', 'e-invoice-register'],
        ]],
        'final' => ['menu' => 'Financial report', 'label' => 'Financial report', 'groups' => [
            'Financial report' => ['trial-balance', 'balance-sheet', 'profit-loss', 'pl-summary'],
        ]],
    ];

    /** Pages that show a section, in the order link() looks for a report. */
    private const SECTION_PAGES = [RegisterReports::class, LedgerReports::class, StockReports::class, AdminReports::class, GstReports::class, PortalReports::class, FinalAccountsReports::class];

    /** Section this page shows (a key of SECTIONS); null = the hidden all-reports page kept for old links. */
    protected static ?string $section = null;

    public static function roleNeeds(): string
    {
        return implode('|', array_unique(array_map(Permissions::report(...), static::sectionKeys())));
    }

    /** Open when the user may see at least one report of the page. */
    public static function canAccess(): bool
    {
        return array_filter(static::sectionKeys(), self::allowed(...)) !== [];
    }

    /** The menu lists reports one by one (PanelMenu), not these pages. */
    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    /** A saved link to a report that moved to another page of the menu goes there. */
    public function mount(): void
    {
        if (static::$section !== null && filled($this->report) && ! in_array($this->report, static::sectionKeys(), true)
            && isset(ReportRegistry::catalogue()[$this->report])) {
            $this->redirect(self::link(request()->query()));
        }
    }

    /** URL of the section page that holds this report. @param array<string, mixed> $parameters */
    public static function link(array $parameters): string
    {
        $key = (string) ($parameters['report'] ?? 'sales-register');
        foreach (self::SECTION_PAGES as $page) {
            if (in_array($key, $page::sectionKeys(), true)) {
                return $page::getUrl($parameters);
            }
        }

        return self::getUrl($parameters);
    }

    /**
     * Report keys on this page, in menu order.
     *
     * @return list<string>
     */
    public static function sectionKeys(): array
    {
        $sections = static::$section === null ? self::SECTIONS : [static::$section => self::SECTIONS[static::$section]];
        $keys = [];
        foreach ($sections as $section) {
            foreach ($section['groups'] as $group) {
                array_push($keys, ...$group);
            }
        }

        return $keys;
    }

    /**
     * Chip groups shown at the top of the page.
     *
     * @return array<string, array<string, string>> group => [key => title]
     */
    public function pickerGroups(): array
    {
        $catalogue = ReportRegistry::catalogue();
        $sections = static::$section === null ? self::SECTIONS : [static::$section => self::SECTIONS[static::$section]];
        $out = [];
        foreach ($sections as $section) {
            foreach ($section['groups'] as $name => $keys) {
                foreach ($keys as $k) {
                    if (isset($catalogue[$k]) && self::allowed($k)) {
                        $out[$name][$k] = $catalogue[$k];
                    }
                }
            }
        }

        return $out;
    }

    public function pickReport(string $key): void
    {
        if (! in_array($key, static::sectionKeys(), true)) {
            return;
        }
        $this->report = $key;
        $this->updatedReport();
    }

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
        $is = fn (string ...$keys) => fn () => in_array($this->reportKey(), $keys, true);

        return $schema->components([
            Grid::make(4)->schema([
                DateInput::make('from')->live()->hidden($is(...self::RETURNS)),
                DateInput::make('to')->live()->hidden($is(...self::RETURNS)),
                Select::make('return_month')->label('Return month')->live()->searchable()
                    ->options(fn () => ReturnPeriod::months())->placeholder(fn () => ReturnPeriod::make(null)->label())
                    ->visible($is(...self::RETURNS)),
                Select::make('return_type')->label('Return')->live()->placeholder('Monthly')
                    ->options(fn () => $this->reportKey() === 'gstr-3b' ? ['quarterly' => 'Quarterly'] : ['iff' => 'IFF', 'quarterly_iff' => 'Quarterly, IFF was sent', 'quarterly' => 'Quarterly, no IFF sent'])
                    ->visible($is('gstr-1', 'gstr-3b')),
                Select::make('return_table')->label('Table')->live()->placeholder('Summary of all tables')->columnSpan(2)
                    ->options(Gstr1::TABLES)->visible($is('gstr-1')),
                Select::make('match')->label('Show')->live()->placeholder('All bills')
                    ->options(GstStatementReport::MATCH)->visible($is('gstr-2a', 'gstr-2b')),
                Select::make('ledger_id')->searchable()->live()
                    ->label(fn () => $this->reportKey() === 'bank-book' ? 'Bank account' : 'Ledger')
                    ->placeholder(fn () => $this->reportKey() === 'bank-book' ? 'All bank accounts' : 'Select an option')
                    ->options(fn () => $this->reportKey() === 'bank-book' ? BankStatementService::accounts()->pluck('name', 'id') : Ledger::query()->orderBy('name')->pluck('name', 'id'))
                    ->visible($is('ledger', 'cash-book', 'bank-book')),
                Select::make('party_id')->label('Party')->placeholder('All parties')->searchable()->live()
                    ->options(fn () => Ledger::query()->whereNotNull('party_type')->orderBy('name')->pluck('name', 'id'))
                    ->visible($is('sales-register', 'purchase-register', 'bill-wise', 'sales-register-product', 'purchase-register-product', 'gst-itc-register', 'gst-output-register')),
                Select::make('product_id')->label('Product')->placeholder('All products')->searchable()->live()
                    ->options(fn () => Product::query()->orderBy('name')->pluck('name', 'id'))
                    ->visible($is('stock-register', 'sales-register-customer', 'purchase-register-supplier')),
                Select::make('category_id')->label('Category')->placeholder('All categories')->live()
                    ->options(fn () => ProductCategory::query()->orderBy('name')->pluck('name', 'id'))
                    ->visible($is('stock-current', 'quantity-product', 'stock-category-register')),
                Select::make('group_id')->label('Group')->searchable()->live()
                    ->options(fn () => AccountGroup::query()->orderBy('name')->pluck('name', 'id'))
                    ->visible($is('group-summary')),
                Select::make('st_style')->label('Format')->live()->placeholder('Standard T-format')
                    ->options(FinalStatement::FORMATS)
                    ->visible($is(...self::STATEMENTS)),
                Select::make('st_detail')->label('View')->live()->placeholder('Detailed')
                    ->options(['detailed' => 'Detailed', 'condensed' => 'Condensed'])
                    ->visible($is('profit-loss', 'balance-sheet')),
                Select::make('st_layout')->label('Layout')->live()->placeholder('Horizontal (T)')
                    ->options(['horizontal' => 'Horizontal (T)', 'vertical' => 'Vertical'])
                    ->visible($is(...self::STATEMENTS)),
                Select::make('st_scale')->label('Amounts in')->live()->placeholder('Rupees')
                    ->options(['none' => 'Rupees', 'thousands' => 'Thousands', 'lakhs' => 'Lakhs', 'crores' => 'Crores'])
                    ->visible($is(...self::STATEMENTS)),
                Grid::make(5)->columnSpanFull()->visible($is(...self::STATEMENTS))->schema([
                    Toggle::make('st_expand')->label('Expand all levels')->live()
                        ->visible(fn ($get) => ($get('st_style') ?? 'tally') === 'tally' && $get('st_detail') !== 'condensed' && $this->reportKey() !== 'pl-summary'),
                    Toggle::make('st_percent')->label('Show percentages')->live(),
                    Toggle::make('st_show_zero')->label('Show zero balances')->live(),
                    Toggle::make('st_gross_profit')->label('Show gross profit (trading)')->live()
                        ->visible(fn () => $this->reportKey() !== 'balance-sheet'),
                    Toggle::make('st_profit_to_capital')->label('Transfer profit to capital')->live()
                        ->visible(fn ($get) => $get('st_style') === 'miracle'),
                ]),
                Select::make('group_by')->label('Group by')->placeholder('Invoice')->live()
                    ->options(['none' => 'Invoice', 'day' => 'Day', 'month' => 'Month', 'year' => 'Year', 'party' => 'Party'])
                    ->visible($is('sales-register', 'purchase-register')),
            ]),
        ]);
    }

    /** @return array<string, mixed> */
    public function filters(): array
    {
        if ($this->isReturn()) {
            $key = $this->reportKey();

            return array_filter([
                'return_month' => $this->return_month,
                'return_type' => in_array($key, ['gstr-1', 'gstr-3b'], true) ? $this->return_type : null,
                'return_table' => $key === 'gstr-1' ? $this->return_table : null,
                'match' => $key === 'gstr-1' || $key === 'gstr-3b' ? null : $this->match,
            ]);
        }
        // With no dates picked, reports open in the panel's financial year (like the app's year picker).
        // A date still being typed, or typed wrong, counts as no date (T-148).
        $from = DateInput::parse($this->from);
        $to = DateInput::parse($this->to);
        $year = $from || $to ? null : WorkingYear::id();

        return array_filter([
            'financial_year_id' => $year,
            'from' => $from, 'to' => $to,
            'ledger_id' => $this->ledger_id, 'party_id' => $this->party_id, 'product_id' => $this->product_id,
            'category_id' => $this->category_id, 'group_by' => $this->group_by, 'group_id' => $this->group_id,
        ] + (in_array($this->reportKey(), self::STATEMENTS, true) ? [
            'style' => $this->st_style, 'detail' => $this->st_detail, 'layout' => $this->st_layout, 'scale' => $this->st_scale,
            'expand' => $this->st_expand ? 1 : null, 'percent' => $this->st_percent ? 1 : null, 'show_zero' => $this->st_show_zero ? 1 : null,
            'profit_to_capital' => (int) $this->st_profit_to_capital, 'gross_profit' => (int) $this->st_gross_profit,
        ] : []), fn ($v) => $v !== null && $v !== '');
    }

    /**
     * Ledger statement links for the T statement's ledger lines. @param array<string, mixed> $st
     *
     * @return array<int, string>
     */
    public function statementLinks(array $st): array
    {
        $out = [];
        foreach (self::allowed('ledger') ? $st['sections'] : [] as $s) {
            foreach ([...$s['left'], ...$s['right']] as $b) {
                foreach ($b['lines'] as $ln) {
                    if (! empty($ln['ledger_id'])) {
                        $out[(int) $ln['ledger_id']] = self::link(array_filter(['report' => 'ledger', 'ledger_id' => (int) $ln['ledger_id'], 'from' => $this->from, 'to' => $this->to]));
                    }
                }
            }
        }

        return $out;
    }

    /** May this user's role and plan open the report? */
    protected static function allowed(string $key): bool
    {
        return Access::report($key);
    }

    /** Selected report, falling back to the first report of this page's section. */
    public function reportKey(): string
    {
        $keys = static::sectionKeys();
        if ($this->report !== null && $this->report !== '' && self::allowed($this->report) && (static::$section === null || in_array($this->report, $keys, true))) {
            return $this->report;
        }

        return collect($keys)->first(fn (string $key): bool => self::allowed($key)) ?? $keys[0] ?? 'sales-register';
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

    /** "Sales & purchase › GST" for the breadcrumb. */
    public function sectionName(): string
    {
        $sections = static::$section === null ? self::SECTIONS : [self::SECTIONS[static::$section]];
        foreach ($sections as $section) {
            foreach ($section['groups'] as $name => $keys) {
                if (in_array($this->reportKey(), $keys, true)) {
                    return in_array($section['label'], [$name, $section['menu']], true) ? $name : $section['label'].' › '.$name;
                }
            }
        }

        return 'Other';
    }

    /** First part of the breadcrumb. */
    public function menuName(): string
    {
        return self::SECTIONS[static::$section ?? 'registers']['menu'];
    }

    /**
     * Extra button beside Print / PDF / Excel.
     *
     * @return array{label: string, icon: string, url: string}|null
     */
    public function mainButton(): ?array
    {
        return null;
    }

    /** A GST return: picked by month, with a file for the portal. */
    public function isReturn(): bool
    {
        return in_array($this->reportKey(), self::RETURNS, true);
    }

    /** The return can be downloaded as the file the GST portal reads. */
    public function hasPortalFile(): bool
    {
        return in_array($this->reportKey(), ['gstr-1', 'gstr-3b'], true);
    }

    /** @return array<string, string> preset => label */
    public function presets(): array
    {
        return $this->isReturn() ? [] : ['today' => 'Today', 'month' => 'This month', 'last_month' => 'Last month', 'quarter' => 'This quarter', 'fy' => 'This FY'];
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
        $this->return_type = null;
        $this->return_table = null;
        $this->match = null;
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
            $textKeys[] = 'narration'; // shown under the particulars of the Bank Book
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

    /**
     * Where a row opens: its voucher, else its ledger statement. @param list<array<string, mixed>> $rows
     *
     * @return array<int, string> row index => url
     */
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
            if (isset($row['return_table'])) {
                $out[$i] = self::link(['report' => $key, 'return_table' => $row['return_table']] + $this->filters());

                continue;
            }
            if (isset($voucherIds[$i]) && $vouchers->has($voucherIds[$i])) {
                $url = VoucherLinks::edit($vouchers->get($voucherIds[$i]));
                if ($url !== null) {
                    $out[$i] = $url;
                }

                continue;
            }
            $ledgerId = $row['ledger_id'] ?? (($row['kind'] ?? null) === 'ledger' ? ($row['id'] ?? null) : null);
            if (is_numeric($ledgerId) && $key !== 'ledger' && self::allowed('ledger')) {
                $out[$i] = self::link(array_filter(['report' => 'ledger', 'ledger_id' => (int) $ledgerId, 'from' => $this->from, 'to' => $this->to]));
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
