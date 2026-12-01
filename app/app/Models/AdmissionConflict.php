<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Model;

class AdmissionConflict extends Model
{
    use Syncable;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['checkin_ids' => 'array', 'device_ids' => 'array', 'reviewed_at' => 'datetime'];
    }

    public function ticket()
    {
        return $this->belongsTo(Ticket::class);
    }
}
