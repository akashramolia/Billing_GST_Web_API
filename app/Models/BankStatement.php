<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A bank statement PDF that was read (module 25). The PDF itself is deleted once it is read. */
class BankStatement extends Model
{
    use BelongsToCompany;

    /** Waiting for its password. */
    public const LOCKED = 'locked';

    /** Read; its entries can be checked and saved. */
    public const REVIEW = 'review';

    public const DONE = 'done';

    protected $fillable = ['ledger_id', 'user_id', 'file_name', 'file_path', 'status', 'from_date', 'to_date', 'opening', 'closing', 'account_mismatch'];

    protected $hidden = ['file_path'];

    protected function casts(): array
    {
        return ['from_date' => 'date', 'to_date' => 'date', 'opening' => 'decimal:2', 'closing' => 'decimal:2', 'account_mismatch' => 'boolean'];
    }

    /**
     * The bank account.
     *
     * @return BelongsTo<Ledger, $this>
     */
    public function ledger(): BelongsTo
    {
        return $this->belongsTo(Ledger::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<BankStatementLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(BankStatementLine::class, 'statement_id')->orderBy('line_no');
    }
}
