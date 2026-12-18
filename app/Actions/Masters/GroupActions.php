<?php

declare(strict_types=1);

namespace App\Actions\Masters;

use App\Domain\Accounting\Audit;
use App\Domain\Exceptions\DomainException;
use App\Enums\GroupNature;
use App\Models\AccountGroup;

/** Accounting group master (module 04). */
final class GroupActions
{
    /** @param array{name: string, parent_id?: int|null, nature?: string|null, notes?: string|null} $data */
    public function save(array $data, ?AccountGroup $group = null): AccountGroup
    {
        $group ??= new AccountGroup;
        $before = $group->exists ? Audit::snapshot($group) : null;
        $parentId = $data['parent_id'] ?? null;

        if ($group->is_system && $parentId !== $group->parent_id) {
            throw new DomainException('Default groups cannot be moved.', 'VALIDATION_FAILED');
        }
        if ($parentId !== null) {
            $parent = AccountGroup::query()->find($parentId);
            if ($parent === null) {
                throw new DomainException('Parent group not found.', 'VALIDATION_FAILED', ['parent_id' => ['Parent group not found.']]);
            }
            if ($group->exists && in_array($parent->id, $group->descendantIds(), true)) {
                throw new DomainException('A group cannot be placed under itself.', 'VALIDATION_FAILED', ['parent_id' => ['A group cannot be placed under itself.']]);
            }
            $group->nature = $parent->nature;
            $group->affects_gross_profit = $parent->affects_gross_profit;
        } elseif (! $group->is_system) {
            if (empty($data['nature'])) {
                throw new DomainException('Choose the group nature.', 'VALIDATION_FAILED', ['nature' => ['Choose the group nature.']]);
            }
            $group->nature = GroupNature::from((string) $data['nature']);
            $group->affects_gross_profit = (bool) ($data['affects_gross_profit'] ?? false);
        }

        if (AccountGroup::query()->where('name', $data['name'])->when($group->exists, fn ($q) => $q->whereKeyNot($group->id))->exists()) {
            throw new DomainException('A group with this name already exists.', 'VALIDATION_FAILED', ['name' => ['A group with this name already exists.']]);
        }

        $group->name = $data['name'];
        $group->parent_id = $parentId;
        $group->notes = $data['notes'] ?? null;
        $group->save();
        Audit::saved($group, $before);

        return $group;
    }

    public function delete(AccountGroup $group): void
    {
        if ($group->is_system) {
            throw new DomainException('Default groups cannot be deleted.', 'GROUP_IN_USE');
        }
        if ($group->children()->exists() || $group->ledgers()->withTrashed()->exists()) {
            throw new DomainException('Group has ledgers or sub-groups.', 'GROUP_IN_USE');
        }
        Audit::deleted($group);
        $group->delete();
    }
}
