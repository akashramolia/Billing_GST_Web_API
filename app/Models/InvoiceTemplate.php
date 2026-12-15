<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InvoiceTemplate extends Model
{
    public $timestamps = false;

    protected $fillable = ['code', 'name', 'view', 'paper', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
