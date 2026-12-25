<?php

declare(strict_types=1);

namespace App\Domain\Accounting;

use App\Enums\GroupNature;
use App\Enums\SystemLedger;
use App\Enums\VoucherType;
use App\Models\Account;
use App\Models\AccountGroup;
use App\Models\Company;
use App\Models\FinancialYear;
use App\Models\GstRate;
use App\Models\Ledger;
use App\Models\VoucherSeries;
use App\Support\Tenancy\CurrentCompany;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Creates a company with default groups, system ledgers, FY and voucher series (module 03, ARCH §8.7).
 */
final class CompanyProvisioner
{
    /**
     * [system_key, name, nature, parent_key, affects_gross_profit]
     */
    public const GROUPS = [
        ['capital', 'Capital Account', GroupNature::Liability, null, false],
        ['loans', 'Loans (Liability)', GroupNature::Liability, null, false],
        ['current_liabilities', 'Current Liabilities', GroupNature::Liability, null, false],
        ['fixed_assets', 'Fixed Assets', GroupNature::Asset, null, false],
        ['current_assets', 'Current Assets', GroupNature::Asset, null, false],
        ['investments', 'Investments', GroupNature::Asset, null, false],
        ['sales', 'Sales Accounts', GroupNature::Income, null, true],
        ['purchase', 'Purchase Accounts', GroupNature::Expense, null, true],
        ['direct_income', 'Direct Income', GroupNature::Income, null, true],
        ['indirect_income', 'Indirect Income', GroupNature::Income, null, false],
        ['direct_expenses', 'Direct Expenses', GroupNature::Expense, null, true],
        ['indirect_expenses', 'Indirect Expenses', GroupNature::Expense, null, false],
        ['duties_taxes', 'Duties & Taxes', GroupNature::Liability, 'current_liabilities', false],
        ['sundry_debtors', 'Sundry Debtors', GroupNature::Asset, 'current_assets', false],
        ['sundry_creditors', 'Sundry Creditors', GroupNature::Liability, 'current_liabilities', false],
        ['bank_accounts', 'Bank Accounts', GroupNature::Asset, 'current_assets', false],
        ['cash_in_hand', 'Cash-in-Hand', GroupNature::Asset, 'current_assets', false],
        ['stock_in_hand', 'Stock-in-Hand', GroupNature::Asset, 'current_assets', false],
        ['branch_divisions', 'Branch / Divisions', GroupNature::Liability, null, false],
        ['reserves', 'Reserves & Surplus', GroupNature::Liability, 'capital', false],
        ['suspense', 'Suspense A/c', GroupNature::Liability, null, false],
    ];

    public function __construct(private readonly CurrentCompany $current) {}

    /** @param array<string, mixed> $attributes */
    public function create(Account $account, array $attributes): Company
    {
        return DB::transaction(function () use ($account, $attributes): Company {
            $booksBegin = isset($attributes['books_begin_date'])
                ? CarbonImmutable::parse($attributes['books_begin_date'])
                : self::fyStart(CarbonImmutable::now());

            $company = new Company($attributes + ['books_begin_date' => $booksBegin]);
            $company->account_id = $account->id;
            $company->settings = array_merge(config('billing.default_settings'), $attributes['settings'] ?? []);
            $company->save();

            $this->current->runAs($company, function () use ($company, $booksBegin): void {
                $this->createGroups();
                $this->createSystemLedgers();
                self::createGstRates();
                $this->createFinancialYear($company, self::fyStart($booksBegin));
            });

            return $company;
        });
    }

    public function createGroups(): void
    {
        $ids = [];
        foreach (self::GROUPS as $sort => [$key, $name, $nature, $parent, $gp]) {
            $group = AccountGroup::query()->create([
                'system_key' => $key,
                'name' => $name,
                'nature' => $nature,
                'parent_id' => $parent ? $ids[$parent] : null,
                'affects_gross_profit' => $gp,
                'is_system' => true,
                'sort' => $sort + 1,
            ]);
            $ids[$key] = $group->id;
        }
    }

    /** GST tax masters the company starts with (T-246). */
    public static function createGstRates(): void
    {
        foreach (config('billing.gst_rates') as $rate) {
            GstRate::query()->create(['rate' => $rate]);
        }
    }

    public function createSystemLedgers(): void
    {
        $groups = AccountGroup::query()->whereNotNull('system_key')->pluck('id', 'system_key');
        foreach (SystemLedger::cases() as $ledger) {
            $model = new Ledger([
                'name' => $ledger->defaultName(),
                'group_id' => $groups[$ledger->groupKey()],
                'opening_balance' => '0',
                'opening_type' => 'dr',
            ]);
            $model->is_system = true;
            $model->system_key = $ledger->value;
            $model->save();
        }
    }

    /** Creates the FY that starts on $start and its default series for all voucher types. */
    public function createFinancialYear(Company $company, CarbonImmutable $start): FinancialYear
    {
        return $this->current->runAs($company, function () use ($start): FinancialYear {
            $label = FinancialYear::labelFor($start);
            $fy = FinancialYear::query()->create([
                'label' => $label,
                'start_date' => $start->toDateString(),
                'end_date' => $start->addYear()->subDay()->toDateString(),
                'is_locked' => false,
            ]);

            $short = substr($label, 2); // 26-27
            foreach (VoucherType::cases() as $type) {
                $previous = VoucherSeries::query()->where('voucher_type', $type->value)
                    ->where('financial_year_id', '!=', $fy->id)->latest('id')->get();
                $templates = $previous->isEmpty()
                    ? collect([['name' => 'Default', 'prefix' => $type->defaultPrefix().'/'.$short.'/', 'suffix' => '', 'padding' => 4, 'is_default' => true]])
                    : $previous->unique('name')->map(fn (VoucherSeries $s) => [
                        'name' => $s->name,
                        'prefix' => str_replace(substr(FinancialYear::labelFor($start->subYear()), 2), $short, $s->prefix),
                        'suffix' => $s->suffix, 'padding' => $s->padding, 'is_default' => $s->is_default,
                    ]);
                foreach ($templates as $t) {
                    VoucherSeries::query()->create($t + ['financial_year_id' => $fy->id, 'voucher_type' => $type->value, 'next_number' => 1]);
                }
            }

            return $fy;
        });
    }

    public static function fyStart(CarbonImmutable $date): CarbonImmutable
    {
        $year = $date->month >= 4 ? $date->year : $date->year - 1;

        return CarbonImmutable::create($year, 4, 1)->startOfDay();
    }
}
