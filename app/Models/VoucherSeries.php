<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\VoucherType;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VoucherSeries extends Model
{
    use BelongsToCompany;

    protected $table = 'voucher_series';

    protected $fillable = ['financial_year_id', 'voucher_type', 'name', 'prefix', 'suffix', 'next_number', 'padding', 'is_default'];

    protected function casts(): array
    {
        return ['voucher_type' => VoucherType::class, 'is_default' => 'boolean', 'next_number' => 'integer', 'padding' => 'integer'];
    }

    public function format(int $number): string
    {
        return $this->prefix.str_pad((string) $number, $this->padding, '0', STR_PAD_LEFT).$this->suffix;
    }

    public function preview(): string
    {
        return $this->format($this->next_number);
    }

    /** @return BelongsTo<FinancialYear, $this> */
    public function financialYear(): BelongsTo
    {
        return $this->belongsTo(FinancialYear::class);
    }

    /** @return HasMany<Voucher, $this> */
    public function vouchers(): HasMany
    {
        return $this->hasMany(Voucher::class, 'series_id');
    }
}
