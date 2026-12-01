<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Model;

class ImportBatch extends Model
{
    use Syncable;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['committed_at' => 'datetime'];
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }
}
