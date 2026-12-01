<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    use Syncable;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['value' => 'array'];
    }
}
