<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** One scan attempt. Append-only: never updated or deleted. */
class CheckinEvent extends Model
{
    use HasUlids;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'admitted' => 'boolean',
            'device_scanned_at' => 'datetime',
            'received_at' => 'datetime',
            'synced_to_cloud_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (CheckinEvent $e) {
            // The only permitted change is stamping cloud sync time.
            if (array_keys($e->getDirty()) !== ['synced_to_cloud_at']) {
                throw new LogicException('Check-in events are append-only.');
            }
        });
        static::deleting(fn () => throw new LogicException('Check-in events are append-only.'));
    }

    public function ticket()
    {
        return $this->belongsTo(Ticket::class);
    }

    public function device()
    {
        return $this->belongsTo(ScannerDevice::class, 'device_id');
    }

    public function scannedGate()
    {
        return $this->belongsTo(EventGate::class, 'scanned_gate_id');
    }

    public function assignedGate()
    {
        return $this->belongsTo(EventGate::class, 'assigned_gate_id');
    }

    public function seatGroup()
    {
        return $this->belongsTo(SeatGroup::class);
    }

    public function overrider()
    {
        return $this->belongsTo(User::class, 'override_by');
    }
}
