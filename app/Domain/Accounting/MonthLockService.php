<?php

declare(strict_types=1);

namespace App\Domain\Accounting;

use App\Domain\Exceptions\DomainException;
use App\Domain\Saas\SubscriberAdmin;
use App\Models\Account;
use App\Models\Company;
use App\Models\FinancialYear;
use App\Models\MonthLock;
use App\Models\User;
use App\Models\Voucher;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Month-wise bill locking (T-227, Akash 24 Dec): in a locked month no voucher can be added, edited,
 * cancelled or deleted until it is unlocked. The business locks its own months; who may unlock
 * is decided in one place, canUnlock(), from config billing.month_unlock_by.
 */
final class MonthLockService
{
    public const UNLOCK_HINT = 'Only the Aristo admin can unlock a month. Contact support to unlock it.';

    /** @var array<int, array<string, true>> locked months per company, for lists */
    private array $months = [];

    /** Throws when the month of $date is locked. Always reads the database. */
    public function assertOpen(int $companyId, string $date): void
    {
        $month = CarbonImmutable::parse($date)->format('Y-m');
        if (MonthLock::query()->withoutGlobalScopes()->where('company_id', $companyId)->where('month', $month)->exists()) {
            throw DomainException::monthLocked(MonthLock::labelOf($month), $this->canUnlock());
        }
    }

    /** For showing a lock on a voucher; the locked months are read once per request. */
    public function isLocked(int $companyId, string $date): bool
    {
        $this->months[$companyId] ??= array_fill_keys(
            MonthLock::query()->withoutGlobalScopes()->where('company_id', $companyId)->pluck('month')->all(), true
        );

        return isset($this->months[$companyId][CarbonImmutable::parse($date)->format('Y-m')]);
    }

    /** May the person behind this request unlock months? An admin logged in as the subscriber counts as the admin. */
    public function canUnlock(): bool
    {
        if (SubscriberAdmin::currentImpersonator() !== null) {
            return true;
        }
        $user = auth()->user();

        // A user the owner added may lock a month when the role allows it, but not unlock it (module 30).
        return config('billing.month_unlock_by') === 'owner' && (! $user instanceof User || $user->account_id === null || $user->isOwner());
    }

    /** Who to ask, for people who may not unlock. */
    public function unlockHint(): string
    {
        return config('billing.month_unlock_by') === 'owner' ? 'Only the owner of the business can unlock a month.' : self::UNLOCK_HINT;
    }

    public function lock(Company $company, string $month, ?User $user): MonthLock
    {
        $start = $this->start($month);
        if ($start->isAfter(CarbonImmutable::now()->startOfMonth())) {
            throw new DomainException('A future month cannot be locked.', 'VALIDATION_FAILED');
        }
        $inYear = FinancialYear::query()->withoutGlobalScopes()->where('company_id', $company->id)
            ->where('start_date', '<=', $start->toDateString())->where('end_date', '>=', $start->toDateString())->exists();
        if (! $inYear) {
            throw DomainException::fyNotFound($start->format('d-m-Y'));
        }

        return DB::transaction(function () use ($company, $month, $user): MonthLock {
            $lock = MonthLock::query()->withoutGlobalScopes()->where('company_id', $company->id)->where('month', $month)->first();
            if ($lock !== null) {
                return $lock;
            }
            $lock = new MonthLock(['month' => $month, 'locked_by' => $user?->id]);
            $lock->company_id = $company->id;
            $lock->save();
            $this->log($company, $month, 'month_locked', $user);

            return $lock;
        });
    }

    /** Unlock from inside the subscriber's own panel or app. */
    public function unlock(Company $company, string $month, ?User $user): void
    {
        $this->start($month);
        if (! $this->canUnlock()) {
            throw new DomainException($this->unlockHint(), 'MONTH_UNLOCK_NOT_ALLOWED');
        }
        $this->remove($company, $month, SubscriberAdmin::currentImpersonator() ?? $user);
    }

    /** Unlock from the admin panel or admin API. A group admin reaches only their own subscribers. */
    public function unlockAsAdmin(User $admin, MonthLock $lock): void
    {
        $company = Company::query()->withoutGlobalScopes()->findOrFail($lock->company_id);
        app(SubscriberAdmin::class)->assertManages($admin, $company->account()->firstOrFail());
        $this->remove($company, $lock->month, $admin);
    }

    /**
     * The months of a year up to today, oldest first, with their vouchers and lock.
     *
     * @return list<array{month: string, label: string, is_locked: bool, locked_by: ?string, locked_at: ?string, sales_count: int, vouchers_count: int}>
     */
    public function months(Company $company, FinancialYear $year): array
    {
        $locks = MonthLock::query()->withoutGlobalScopes()->with('locker')->where('company_id', $company->id)->get()->keyBy('month');
        $counts = Voucher::query()->withoutGlobalScopes()->where('company_id', $company->id)->where('financial_year_id', $year->id)
            ->selectRaw("DATE_FORMAT(date, '%Y-%m') as month, count(*) as vouchers, sum(voucher_type = 'sales') as sales")
            ->groupBy('month')->toBase()->get()->keyBy('month');

        $rows = [];
        $last = CarbonImmutable::now()->min(CarbonImmutable::parse($year->end_date));
        for ($m = CarbonImmutable::parse($year->start_date)->startOfMonth(); $m->lessThanOrEqualTo($last); $m = $m->addMonth()) {
            $key = $m->format('Y-m');
            $lock = $locks->get($key);
            $rows[] = [
                'month' => $key,
                'label' => MonthLock::labelOf($key),
                'is_locked' => $lock !== null,
                'locked_by' => $lock?->locker?->name,
                'locked_at' => $lock?->created_at?->toIso8601String(),
                'sales_count' => (int) ($counts[$key]->sales ?? 0),
                'vouchers_count' => (int) ($counts[$key]->vouchers ?? 0),
            ];
        }

        return $rows;
    }

    /**
     * Locked months of all companies of a subscriber, newest first.
     *
     * @return Collection<int, MonthLock>
     */
    public static function ofAccount(Account $account): Collection
    {
        return MonthLock::query()->withoutGlobalScopes()->with(['company', 'locker'])
            ->whereIn('company_id', Company::query()->withoutGlobalScopes()->where('account_id', $account->id)->select('id'))
            ->orderByDesc('month')->orderBy('company_id')->get();
    }

    private function start(string $month): CarbonImmutable
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            throw new DomainException('Choose a month.', 'VALIDATION_FAILED', ['month' => ['Choose a month.']]);
        }

        return CarbonImmutable::parse($month.'-01');
    }

    private function remove(Company $company, string $month, ?User $by): void
    {
        DB::transaction(function () use ($company, $month, $by): void {
            $deleted = MonthLock::query()->withoutGlobalScopes()->where('company_id', $company->id)->where('month', $month)->delete();
            if ($deleted > 0) {
                $this->log($company, $month, 'month_unlocked', $by);
            }
        });
    }

    /** Shown in the company's History. */
    private function log(Company $company, string $month, string $event, ?User $by): void
    {
        unset($this->months[$company->id]);
        activity('audit')->performedOn($company)->causedBy($by)->event($event)
            ->withProperties(['old' => null, 'attributes' => ['month' => MonthLock::labelOf($month)], 'company_id' => $company->id,
                'ip' => app()->runningInConsole() ? null : request()->ip()])
            ->log($event);
    }
}
