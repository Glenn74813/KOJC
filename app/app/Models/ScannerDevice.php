<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Model;

class ScannerDevice extends Model
{
    use Syncable;

    public const STATUSES = ['pending', 'active', 'suspended', 'revoked', 'lost'];

    protected $guarded = [];

    protected $hidden = ['public_key'];

    protected function casts(): array
    {
        return [
            'enrolled_at' => 'datetime',
            'lease_expires_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'last_sync_at' => 'datetime',
            'force_sync_requested_at' => 'datetime',
            'rotation_requested_at' => 'datetime',
            'renewal_allowed_until' => 'datetime',
            'battery_charging' => 'boolean',
        ];
    }

    public function assignments()
    {
        return $this->hasMany(ScannerDeviceAssignment::class, 'device_id')->latest('effective_from');
    }

    public function currentAssignment()
    {
        return $this->hasOne(ScannerDeviceAssignment::class, 'device_id')->where('status', 'active')->latestOfMany('effective_from');
    }

    /**
     * The key the phone uses now: the newest one not withdrawn that the phone has used. A key issued but never
     * collected (reply lost) does not count, so an expired key in use still shows as expired.
     */
    public function currentCredential()
    {
        return $this->hasOne(DeviceCredential::class, 'device_id')->whereNull('revoked_at')->whereNotNull('last_used_at')->latestOfMany('last_used_at');
    }

    public function credentials()
    {
        return $this->hasMany(DeviceCredential::class, 'device_id')->latest('issued_at');
    }

    public function statusHistory()
    {
        return $this->hasMany(DeviceStatusHistory::class, 'device_id')->latest('created_at');
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
