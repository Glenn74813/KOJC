<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Model;

class ScannerDeviceAssignment extends Model
{
    use Syncable;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['effective_from' => 'datetime', 'effective_until' => 'datetime'];
    }

    public function device()
    {
        return $this->belongsTo(ScannerDevice::class, 'device_id');
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function gate()
    {
        return $this->belongsTo(EventGate::class, 'gate_id');
    }

    public function staff()
    {
        return $this->belongsTo(User::class, 'staff_user_id');
    }
}
