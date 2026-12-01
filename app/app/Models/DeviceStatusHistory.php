<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class DeviceStatusHistory extends Model
{
    use HasUlids;

    const UPDATED_AT = null;

    protected $table = 'device_status_history';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn ($m) => $m->origin ??= config('ems.origin'));
    }

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
