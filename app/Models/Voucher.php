<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Accounting\MonthLockService;
use App\Enums\PaymentMode;
use App\Enums\VoucherStatus;
use App\Enums\VoucherType;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Spatie\Activitylog\Models\Activity;

/**
 * Every transaction (sales invoice, purchase, receipt, payment, journal, CN, DN).
 * Postings are written only by App\Domain\Accounting\PostingEngine (RULES B2).
 */
class Voucher extends Model
{
    use BelongsToCompany;

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'voucher_type' => VoucherType::class,
            'status' => VoucherStatus::class,
            'payment_mode' => PaymentMode::class,
            'date' => 'date',
            'reference_date' => 'date',
            'due_date' => 'date',
            'cheque_date' => 'date',
            'cancelled_at' => 'datetime',
            'is_interstate' => 'boolean',
            'reverse_charge' => 'boolean',
            'itc_eligible' => 'boolean',
            'moves_stock' => 'boolean',
            'taxable_total' => 'decimal:2',
            'cgst_total' => 'decimal:2',
            'sgst_total' => 'decimal:2',
            'igst_total' => 'decimal:2',
            'round_off' => 'decimal:2',
            'grand_total' => 'decimal:2',
        ];
    }

    /** @return HasMany<VoucherItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(VoucherItem::class)->orderBy('line_no');
    }

    /** @return HasMany<LedgerEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }

    /** @return HasMany<BillReference, $this> */
    public function billReferences(): HasMany
    {
        return $this->hasMany(BillReference::class);
    }

    /** @return BelongsTo<Ledger, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Ledger::class, 'party_ledger_id')->withTrashed();
    }

    /** @return BelongsTo<Ledger, $this> */
    public function cashBankLedger(): BelongsTo
    {
        return $this->belongsTo(Ledger::class, 'cash_bank_ledger_id')->withTrashed();
    }

    /** @return BelongsTo<Ledger, $this> */
    public function mainLedger(): BelongsTo
    {
        return $this->belongsTo(Ledger::class, 'main_ledger_id')->withTrashed();
    }

    /** @return BelongsTo<State, $this> */
    public function placeOfSupply(): BelongsTo
    {
        return $this->belongsTo(State::class, 'place_of_supply_state_id');
    }

    /** @return BelongsTo<FinancialYear, $this> */
    public function financialYear(): BelongsTo
    {
        return $this->belongsTo(FinancialYear::class);
    }

    /** @return BelongsTo<VoucherSeries, $this> */
    public function series(): BelongsTo
    {
        return $this->belongsTo(VoucherSeries::class, 'series_id');
    }

    /** @return BelongsTo<Voucher, $this> */
    public function originalVoucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class, 'original_voucher_id');
    }

    /** @return BelongsTo<Salesman, $this> */
    public function salesman(): BelongsTo
    {
        return $this->belongsTo(Salesman::class);
    }

    /**
     * The invoice that billed this challan or proforma.
     *
     * @return BelongsTo<Voucher, $this>
     */
    public function billedIn(): BelongsTo
    {
        return $this->belongsTo(Voucher::class, 'billed_in_id');
    }

    /**
     * Challans and proformas billed in this invoice.
     *
     * @return HasMany<Voucher, $this>
     */
    public function sources(): HasMany
    {
        return $this->hasMany(Voucher::class, 'billed_in_id')->orderBy('date')->orderBy('id');
    }

    /** @return HasOne<EInvoice, $this> */
    public function eInvoice(): HasOne
    {
        return $this->hasOne(EInvoice::class);
    }

    /**
     * The e-way bill in force or being made; cancelled ones are left out.
     *
     * @return HasOne<EwayBill, $this>
     */
    public function ewayBill(): HasOne
    {
        return $this->hasOne(EwayBill::class)->where('status', '<>', EwayBill::CANCELLED);
    }

    /** Lines are ledgers with an amount before GST: notes without stock, GST expenses and fixed assets. */
    public function hasLedgerLines(): bool
    {
        return $this->note_type === 'financial' || $this->voucher_type->hasLedgerLines();
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @param Builder<Voucher> $query */
    public function scopePosted(Builder $query): void
    {
        $query->where('status', VoucherStatus::Posted->value);
    }

    /** @param Builder<Voucher> $query */
    public function scopeOfType(Builder $query, VoucherType $type): void
    {
        $query->where('voucher_type', $type->value);
    }

    public function isCancelled(): bool
    {
        return $this->status === VoucherStatus::Cancelled;
    }

    /** Its month is locked (T-227). */
    public function isMonthLocked(): bool
    {
        return app(MonthLockService::class)->isLocked($this->company_id, $this->date->toDateString());
    }

    /**
     * Made in Tally, while the Tally sync is on: it is changed in Tally only (module 24).
     *
     * @return HasOne<TallyLink, $this>
     */
    public function tallyLink(): HasOne
    {
        return $this->hasOne(TallyLink::class, 'record_id')->where('kind', TallyLink::VOUCHER)->where('origin', TallyLink::FROM_TALLY)
            ->whereHas('connection', fn ($q) => $q->whereIn('status', [TallyConnection::ACTIVE, TallyConnection::PAUSED]));
    }

    public function isManagedInTally(): bool
    {
        return $this->tallyLink !== null;
    }

    public function isReadOnly(): bool
    {
        return $this->isCancelled() || $this->billed_in_id !== null || $this->isMonthLocked() || $this->isManagedInTally();
    }

    /** @return Collection<int, Activity> */
    public function history(): Collection
    {
        return Activity::query()->where('subject_type', self::class)->where('subject_id', $this->id)->with('causer')->latest('id')->get();
    }
}
