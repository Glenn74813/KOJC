<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Concerns\HasUlids;

/**
 * Conventions for records that sync between cloud, on-site servers and devices:
 * ULID primary key, `origin` stamped on create, `row_version` bumped on update.
 */
trait Syncable
{
    use HasUlids;

    /**
     * Store every date in UTC. Laravel keeps the clock time of a value like
     * "2026-12-01T08:57:00+08:00" and drops the offset; convert it first so
     * Manila times typed in the admin are saved as the right instant.
     */
    public function fromDateTime($value)
    {
        return empty($value) ? $value : $this->asDateTime($value)->utc()->format($this->getDateFormat());
    }

    public static function bootSyncable(): void
    {
        static::creating(function ($model) {
            $model->origin ??= config('ems.origin');
        });

        static::updating(function ($model) {
            if (! $model->isDirty('row_version')) {
                $model->row_version = ((int) $model->getOriginal('row_version')) + 1;
            }
        });
    }
}
