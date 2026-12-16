<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Domain\Exceptions\DomainException;
use App\Domain\Reports\ReportRegistry;
use App\Filament\App\Support\WorkingYear;
use App\Models\AccountGroup;
use App\Models\Ledger;
use App\Models\Product;
use App\Models\ProductCategory;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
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

    /** Report groups for the picker. @var array<string, list<string>> */
    private const GROUPS = [
        'Sales & purchase' => ['sales-register', 'sales-register-customer', 'sales-register-product', 'sales-summary-monthly', 'purchase-register', 'gst-rate-wise', 'gst-output', 'gst-input', 'hsn-summary'],
        'Stock' => ['stock-current', 'stock-register', 'quantity-product', 'quantity-monthly', 'quantity-category', 'quantity-total'],
        'Outstanding' => ['outstanding-customer', 'outstanding-supplier', 'receivables', 'payables', 'bill-wise'],
        'Books' => ['day-book', 'cash-book', 'bank-book', 'ledger', 'voucher-register', 'journal-register', 'payment-register', 'receipt-register', 'credit-note-register', 'debit-note-register'],
        'Final accounts' => ['trial-balance', 'group-summary', 'profit-loss', 'pl-summary', 'balance-sheet'],
    ];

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
        ], fn ($v) => $v !== null && $v !== '');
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

    public function exportUrl(string $format): string
    {
        return route('filament.app.report.export', array_merge(['tenant' => Filament::getTenant(), 'key' => $this->reportKey(), 'format' => $format], $this->filters()));
    }
}
