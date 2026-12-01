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
