<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Model;

class SyncRun extends Model
{
    use Syncable;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['counts' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
    }
}
