<?php

declare(strict_types=1);

namespace App\Filament\App\Support;

use App\Models\FinancialYear;
use App\Support\Tenancy\CurrentCompany;

/**
 * The financial year the web panel works in, like the year picker in the app.
 * Kept in the session per company; defaults to the year that contains today, else the latest year.
 * The dashboard, voucher lists, reports and the numbering page start from it.
 */
final class WorkingYear
{
    private const SESSION_KEY = 'working_year.';

    public static function get(): ?FinancialYear
    {
        $companyId = app(CurrentCompany::class)->id();
        if ($companyId === null) {
            return null;
        }
        $chosen = session()->get(self::SESSION_KEY.$companyId);
        $year = is_numeric($chosen) ? FinancialYear::query()->find((int) $chosen) : null;

        return $year ?? self::current();
    }

    public static function id(): ?int
    {
        return self::get()?->id;
    }

    public static function set(FinancialYear $year): void
    {
        $companyId = app(CurrentCompany::class)->id();
        if ($companyId !== null && (int) $year->company_id === $companyId) {
            session()->put(self::SESSION_KEY.$companyId, $year->id);
        }
    }

    /** The year that contains today, else the latest one. */
    public static function current(): ?FinancialYear
    {
        $today = now()->toDateString();

        return FinancialYear::query()->where('start_date', '<=', $today)->where('end_date', '>=', $today)->first()
            ?? FinancialYear::query()->orderByDesc('start_date')->first();
    }

    /** @return array<int, string> */
    public static function options(): array
    {
        return FinancialYear::query()->orderByDesc('start_date')->pluck('label', 'id')->all();
    }
}
