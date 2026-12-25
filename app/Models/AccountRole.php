<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\Permissions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A role of a subscriber's own users (module 30): which screens and actions they may use.
 *
 * @property array<string, list<string>> $permissions
 */
class AccountRole extends Model
{
    protected $fillable = ['name', 'permissions'];

    protected function casts(): array
    {
        return ['permissions' => 'array'];
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class)->whereNull('removed_at');
    }

    public function allows(string $area, string $action): bool
    {
        return in_array($action, Permissions::AREAS[$area]['actions'] ?? [], true) && in_array($action, $this->permissions[$area] ?? [], true);
    }

    /**
     * "Sales invoices…: View, Add" lines for lists.
     *
     * @return list<string>
     */
    public function summary(): array
    {
        $out = [];
        foreach (Permissions::clean($this->permissions) as $area => $actions) {
            $out[] = Permissions::AREAS[$area]['label'].($actions === ['use'] ? '' : ': '.implode(', ', array_map(fn (string $a): string => Permissions::ACTIONS[$a], $actions)));
        }

        return $out;
    }
}
