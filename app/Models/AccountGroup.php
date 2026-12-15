<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\GroupNature;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountGroup extends Model
{
    use BelongsToCompany;

    protected $fillable = ['parent_id', 'name', 'nature', 'affects_gross_profit', 'is_system', 'system_key', 'sort', 'notes'];

    protected function casts(): array
    {
        return ['nature' => GroupNature::class, 'affects_gross_profit' => 'boolean', 'is_system' => 'boolean'];
    }

    /** @return BelongsTo<AccountGroup, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(AccountGroup::class, 'parent_id');
    }

    /** @return HasMany<AccountGroup, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(AccountGroup::class, 'parent_id');
    }

    /** @return HasMany<Ledger, $this> */
    public function ledgers(): HasMany
    {
        return $this->hasMany(Ledger::class, 'group_id');
    }

    public function isPrimary(): bool
    {
        return $this->parent_id === null;
    }

    /** IDs of this group and all descendants. @return list<int> */
    public function descendantIds(): array
    {
        $all = static::query()->get(['id', 'parent_id'])->groupBy('parent_id');
        $ids = [$this->id];
        $stack = [$this->id];
        while ($stack) {
            $current = array_pop($stack);
            foreach ($all->get($current, collect()) as $child) {
                $ids[] = $child->id;
                $stack[] = $child->id;
            }
        }

        return $ids;
    }

    public static function idForKey(string $systemKey): int
    {
        return (int) static::query()->where('system_key', $systemKey)->value('id');
    }
}
