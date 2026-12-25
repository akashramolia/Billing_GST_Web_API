<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A person working for a subscriber: added by its owner, with a role (module 30). The same person can work for
 * several subscribers, and may own an account too. Name and mobile are as this owner wrote them.
 */
class AccountMember extends Model
{
    protected $attributes = ['is_active' => true];

    protected $fillable = ['name', 'mobile'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<AccountRole, $this> */
    public function role(): BelongsTo
    {
        return $this->belongsTo(AccountRole::class, 'account_role_id');
    }

    /**
     * Companies of this subscriber that the owner assigned to them.
     *
     * @return BelongsToMany<Company, $this>
     */
    public function companies(): BelongsToMany
    {
        return $this->belongsToMany(Company::class)->orderBy('companies.name');
    }
}
