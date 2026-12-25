<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A supplier's bill or note on the portal. Always reached through its statement, which belongs to the company. */
class GstStatementLine extends Model
{
    public const INVOICE = 'inv';

    public const CREDIT = 'cn';

    public const DEBIT = 'dn';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'doc_date' => 'date', 'value' => 'decimal:2', 'taxable' => 'decimal:2', 'igst' => 'decimal:2', 'cgst' => 'decimal:2',
            'sgst' => 'decimal:2', 'cess' => 'decimal:2', 'reverse_charge' => 'boolean', 'itc_available' => 'boolean',
        ];
    }

    /** @return BelongsTo<GstStatement, $this> */
    public function statement(): BelongsTo
    {
        return $this->belongsTo(GstStatement::class, 'statement_id');
    }
}
