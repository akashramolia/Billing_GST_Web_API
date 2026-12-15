<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Plan extends Model
{
    protected $fillable = ['code', 'name', 'price', 'interval', 'limits', 'is_active', 'sort'];

    protected function casts(): array
    {
        return ['limits' => 'array', 'is_active' => 'boolean', 'price' => 'decimal:2'];
    }
}
