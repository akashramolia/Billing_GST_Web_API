<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One month of GSTR-2A or GSTR-2B as downloaded from the GST portal (module 27). */
class GstStatement extends Model
{
    use BelongsToCompany;

    public const KINDS = ['2a' => 'GSTR-2A', '2b' => 'GSTR-2B'];

    protected $fillable = ['user_id', 'kind', 'month', 'file_name'];

    /** @return HasMany<GstStatementLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(GstStatementLine::class, 'statement_id');
    }
}
