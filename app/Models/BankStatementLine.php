<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One entry of a bank statement (module 25). */
class BankStatementLine extends Model
{
    use BelongsToCompany;

    public const NEW = 'new';

    /** Someone already entered it by hand: voucher_id is that voucher. */
    public const MATCHED = 'matched';

    /** Already saved from an earlier statement. */
    public const DUPLICATE = 'duplicate';

    public const IMPORTED = 'imported';

    protected $fillable = [
        'statement_id', 'ledger_id', 'line_no', 'date', 'narration', 'reference', 'withdrawal', 'deposit', 'balance', 'balance_ok',
        'fingerprint', 'match_key', 'counter_ledger_id', 'status', 'selected', 'voucher_id', 'error',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date', 'withdrawal' => 'decimal:2', 'deposit' => 'decimal:2', 'balance' => 'decimal:2',
            'balance_ok' => 'boolean', 'selected' => 'boolean',
        ];
    }

    /** @return BelongsTo<BankStatement, $this> */
    public function statement(): BelongsTo
    {
        return $this->belongsTo(BankStatement::class, 'statement_id');
    }

    /** @return BelongsTo<Ledger, $this> */
    public function counterLedger(): BelongsTo
    {
        return $this->belongsTo(Ledger::class, 'counter_ledger_id');
    }

    /** @return BelongsTo<Voucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    public function isDeposit(): bool
    {
        return Money::of($this->deposit)->isPositive();
    }

    public function amount(): string
    {
        return $this->isDeposit() ? (string) $this->deposit : (string) $this->withdrawal;
    }
}
