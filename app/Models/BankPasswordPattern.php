<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * How a bank builds the password of its statement PDFs, e.g. "{name:4:lower}{dob:DDMM}" (module 25). Shared by all
 * companies and free of personal data. Never sent to a screen or the API.
 */
class BankPasswordPattern extends Model
{
    protected $fillable = ['bank', 'pattern', 'source', 'uses', 'last_used_at'];

    protected $hidden = ['pattern'];

    protected function casts(): array
    {
        return ['last_used_at' => 'datetime', 'uses' => 'integer'];
    }
}
