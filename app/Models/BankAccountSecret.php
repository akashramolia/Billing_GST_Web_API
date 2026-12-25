<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * What opens the statements of one bank account: the last password and what its parts stand for (module 25).
 * Encrypted in the database; never sent to a screen, the API, an export or a log.
 *
 * @property array<string, list<string>> $facts
 */
class BankAccountSecret extends Model
{
    use BelongsToCompany;

    protected $fillable = ['ledger_id', 'facts'];

    protected $hidden = ['facts'];

    protected function casts(): array
    {
        return ['facts' => 'encrypted:array'];
    }
}
