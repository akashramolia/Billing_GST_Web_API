<?php

declare(strict_types=1);

namespace App\Domain\Backup;

use App\Domain\Inventory\FifoStockService;
use App\Domain\Reports\FinalAccounts;
use App\Enums\BillRefType;
use App\Enums\GroupNature;
use App\Enums\SystemLedger;
use App\Enums\VoucherType;
use App\Models\Company;
use App\Models\FinancialYear;
use App\Models\Ledger;
use App\Models\Product;
use App\Models\StockMovement;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The rows that go into the restorable part of a backup (module 20). Whole company: every row as it is. One year: that
 * year's entries, with the balances, profit and stock of earlier years written into the opening balances, so the restored
 * year shows the same reports. Run it with the company as the current one.
 */
final class BackupData
{
    /** Tables in the order they are restored. */
    public const TABLES = ['units', 'account_groups', 'product_categories', 'products', 'salesmen', 'financial_years', 'voucher_series', 'gst_rates', 'ledgers',
        'vouchers', 'voucher_items', 'ledger_entries', 'bill_references', 'stock_movements', 'month_locks', 'eway_bills', 'e_invoices'];

    /** @var array<int, array{0: string, 1: string}>|null ledger id => opening balance and side at the start of the year */
    private ?array $openings = null;

    /** @var list<array<string, mixed>> stock movements that carry the stock into the year */
    private array $openingStock = [];

    /** @var array<int, array{0: string, 1: string}> product id => opening quantity and average rate */
    private array $openingProducts = [];

    /** @var array<int, true> vouchers of the year */
    private array $voucherIds = [];

    /** @var array<int, true> bill references of the year */
    private array $billIds = [];

    /** @var array<string, array{0: int, 1: string}> "bill id|date|product" => challan that the stock movement belongs to in the year alone */
    private array $challanMoves = [];

    public function __construct(private readonly Company $company, private readonly ?FinancialYear $year = null)
    {
        if ($year !== null) {
            $this->prepareYear($year);
        }
    }

    public function booksBegin(): string
    {
        return max($this->company->booksBeginDate(), $this->year?->start_date->toDateString() ?? '');
    }

    /** @return \Generator<int, array<string, mixed>> */
    public function rows(string $table): \Generator
    {
        if ($table === 'stock_movements') {
            yield from $this->openingStock;
        }
        foreach ($this->query($table)->lazy(1000) as $row) {
            $row = (array) $row;
            unset($row['company_id']);
            yield $this->year === null ? $row : $this->forYear($table, $row);
        }
    }

    public function query(string $table): Builder
    {
        $company = $this->company->id;
        $year = $this->year;
        $own = DB::table($table)->when($table !== 'voucher_items', fn (Builder $q) => $q->where("{$table}.company_id", $company))->orderBy("{$table}.id");

        return match ($table) {
            'voucher_items' => $own->join('vouchers', 'vouchers.id', '=', 'voucher_items.voucher_id')->where('vouchers.company_id', $company)
                ->when($year, fn (Builder $q) => $q->where('vouchers.financial_year_id', $year?->id))->select('voucher_items.*'),
            'bill_references', 'eway_bills', 'e_invoices' => $own->when($year, fn (Builder $q) => $q->join('vouchers', 'vouchers.id', '=', $table.'.voucher_id')
                ->where('vouchers.financial_year_id', $year?->id))->select($table.'.*'),
            // Products may use the built-in units (no company) as well as the company's own.
            'units' => DB::table('units')->where(fn (Builder $q) => $q->where('company_id', $company)->orWhereNull('company_id'))->orderBy('id')->select('units.*', DB::raw('company_id is null as is_global')),
            'financial_years' => $own->when($year, fn (Builder $q) => $q->where('id', $year?->id)),
            'voucher_series', 'vouchers', 'ledger_entries' => $own->when($year, fn (Builder $q) => $q->where('financial_year_id', $year?->id)),
            'stock_movements' => $own->when($year, fn (Builder $q) => $q->whereBetween('date', [$this->booksBegin(), $year?->end_date->toDateString()])),
            'month_locks' => $own->when($year, fn (Builder $q) => $q->whereBetween('month', [$year?->start_date->format('Y-m'), $year?->end_date->format('Y-m')])),
            default => $own,
        };
    }

    private function prepareYear(FinancialYear $year): void
    {
        $this->voucherIds = array_fill_keys(array_map(intval(...), DB::table('vouchers')->where('company_id', $this->company->id)->where('financial_year_id', $year->id)->pluck('id')->all()), true);
        $this->billIds = array_fill_keys(array_map(intval(...), $this->query('bill_references')->pluck('bill_references.id')->all()), true);

        // A challan of this year that is billed in another year is open again when the year stands alone, so it takes its stock back.
        $challans = DB::table('vouchers')->join('voucher_items', 'voucher_items.voucher_id', '=', 'vouchers.id')
            ->where('vouchers.company_id', $this->company->id)->where('vouchers.financial_year_id', $year->id)->whereNotNull('vouchers.billed_in_id')
            ->whereIn('vouchers.voucher_type', [VoucherType::DeliveryChallan->value, VoucherType::PurchaseChallan->value])
            ->get(['vouchers.id', 'vouchers.billed_in_id', 'vouchers.date', 'vouchers.voucher_type', 'voucher_items.product_id']);
        foreach ($challans as $c) {
            if (! isset($this->voucherIds[(int) $c->billed_in_id])) {
                $this->challanMoves[$c->billed_in_id.'|'.substr((string) $c->date, 0, 10).'|'.$c->product_id] ??= [(int) $c->id, (string) $c->voucher_type];
            }
        }

        // In the first year the opening balances and opening stock are the ones already on the masters.
        if ($year->start_date->toDateString() <= $this->company->booksBeginDate()) {
            $this->openingStock = StockMovement::query()->where('date', '<', $this->booksBegin())->orderBy('id')->toBase()->get()
                ->map(fn ($r): array => array_diff_key((array) $r, ['company_id' => 1]))->values()->all();

            return;
        }

        $accounts = app(FinalAccounts::class);
        $start = $year->start_date->toDateString();
        $onFirstDay = $accounts->entrySums($start, $start);
        $balances = $accounts->trialBalance($start)['ledgers']; // earlier profit is in the Profit & Loss ledger
        $natures = $accounts->groupNatures();
        $profitLedger = SystemLedger::ProfitLoss->value;
        foreach (Ledger::withTrashed()->get(['id', 'group_id', 'system_key']) as $l) {
            $isPl = in_array($natures[$l->group_id] ?? '', [GroupNature::Income->value, GroupNature::Expense->value], true);
            $signed = $isPl && $l->system_key !== $profitLedger ? BigDecimal::zero()
                : ($balances[$l->id] ?? BigDecimal::zero())->minus($onFirstDay[$l->id] ?? BigDecimal::zero());
            $this->openings[$l->id] = [Money::str($signed->abs()), $signed->isNegative() ? 'cr' : 'dr'];
        }

        $before = $year->start_date->subDay()->toDateString();
        $fifo = app(FifoStockService::class);
        $movements = StockMovement::query()->where('date', '<=', $before)->orderBy('product_id')->orderBy('date')
            ->orderByRaw("CASE WHEN direction = 'in' THEN 0 ELSE 1 END")->orderBy('id')->get()->groupBy('product_id');
        foreach ($movements as $productId => $list) {
            $stock = $fifo->simulate($list);
            $value = BigDecimal::zero();
            $add = function (string $direction, BigDecimal $qty, BigDecimal $rate) use ($productId, $before): void {
                $this->openingStock[] = ['id' => 0, 'product_id' => (int) $productId, 'voucher_id' => null, 'voucher_item_id' => null, 'date' => $before,
                    'direction' => $direction, 'qty' => Money::str($qty, 3), 'rate' => Money::str($rate, 4), 'value' => Money::str($qty->multipliedBy($rate)), 'source' => 'opening'];
            };
            if ($stock['qty']->isNegative()) {
                $add('out', $stock['qty']->abs(), BigDecimal::zero());
            } else {
                foreach ($stock['layers'] as $layer) {
                    if ($layer['remaining']->isPositive()) {
                        $add('in', $layer['remaining'], $layer['rate']);
                        $value = $value->plus($layer['remaining']->multipliedBy($layer['rate']));
                    }
                }
            }
            $this->openingProducts[(int) $productId] = $stock['qty']->isPositive()
                ? [Money::str($stock['qty'], 3), (string) $value->dividedBy($stock['qty'], 4, RoundingMode::HalfUp)] : ['0', '0'];
        }
        foreach (Product::withTrashed()->pluck('id') as $id) {
            $this->openingProducts[(int) $id] ??= ['0', '0'];
        }
    }

    /** Links that leave the year are cut and openings replaced. @param array<string, mixed> $row @return array<string, mixed> */
    private function forYear(string $table, array $row): array
    {
        $outside = fn (?int $voucherId): bool => $voucherId !== null && ! isset($this->voucherIds[$voucherId]);
        switch ($table) {
            case 'ledgers':
                if ($this->openings !== null) {
                    [$row['opening_balance'], $row['opening_type']] = $this->openings[(int) $row['id']] ?? ['0', 'dr'];
                }
                break;
            case 'products':
                if (isset($this->openingProducts[(int) $row['id']])) {
                    [$row['opening_qty'], $row['opening_rate']] = $this->openingProducts[(int) $row['id']];
                }
                break;
            case 'vouchers':
                foreach (['original_voucher_id', 'billed_in_id'] as $k) {
                    $row[$k] = $outside($row[$k] === null ? null : (int) $row[$k]) ? null : $row[$k];
                }
                break;
            case 'bill_references':
                // Paid against a bill of another year: that bill is part of the opening balance now.
                if ($row['against_id'] !== null && ! isset($this->billIds[(int) $row['against_id']])) {
                    $row['against_id'] = null;
                    $row['ref_type'] = BillRefType::OnAccount->value;
                }
                break;
            case 'voucher_items':
                if (is_string($row['allocations'])) {
                    $row['allocations'] = json_encode(array_map(function (array $a): array {
                        return isset($a['bill_reference_id']) && ! isset($this->billIds[(int) $a['bill_reference_id']]) ? ['type' => BillRefType::OnAccount->value, 'bill_reference_id' => null] + $a : $a;
                    }, (array) json_decode($row['allocations'], true)));
                }
                break;
            case 'stock_movements':
                if ($outside($row['voucher_id'] === null ? null : (int) $row['voucher_id'])) {
                    [$row['voucher_id'], $source] = $this->challanMoves[$row['voucher_id'].'|'.substr((string) $row['date'], 0, 10).'|'.$row['product_id']] ?? [null, $row['source']];
                    $row['source'] = $source;
                    $row['voucher_item_id'] = null;
                }
                break;
        }

        return $row;
    }
}
