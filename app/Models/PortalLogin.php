<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** User name and password of the e-way bill or e-invoice portal. The password is encrypted and never sent back (module 28). */
class PortalLogin extends Model
{
    use BelongsToCompany;

    public const SERVICES = ['eway' => 'E-way bill', 'einvoice' => 'E-invoice'];

    protected $guarded = ['id', 'company_id'];

    protected $hidden = ['password'];

    protected function casts(): array
    {
        return ['password' => 'encrypted'];
    }
}
