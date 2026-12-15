<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class State extends Model
{
    public $timestamps = false;

    protected $fillable = ['name', 'gst_code', 'is_ut'];

    protected function casts(): array
    {
        return ['is_ut' => 'boolean'];
    }

    public function getLabelAttribute(): string
    {
        return $this->gst_code.' - '.$this->name;
    }
}
