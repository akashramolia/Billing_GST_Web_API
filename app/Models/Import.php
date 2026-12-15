<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class Import extends Model
{
    use BelongsToCompany;

    protected $fillable = ['user_id', 'type', 'file_path', 'mode', 'status', 'summary', 'errors'];

    protected function casts(): array
    {
        return ['summary' => 'array', 'errors' => 'array'];
    }
}
