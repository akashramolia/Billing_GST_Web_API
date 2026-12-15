<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\AccountGroup;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin AccountGroup */
class GroupResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'parent_id' => $this->parent_id,
            'nature' => $this->nature->value,
            'is_primary' => $this->parent_id === null,
            'affects_gross_profit' => $this->affects_gross_profit,
            'is_system' => $this->is_system,
            'system_key' => $this->system_key,
            'notes' => $this->notes,
        ];
    }
}
