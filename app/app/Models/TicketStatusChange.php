<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** Append-only delta feed for scanners. `seq` is server-local; `id` is global. */
class TicketStatusChange extends Model
{
    use HasUlids;

    public $timestamps = false;

    protected $primaryKey = 'seq';

    public $incrementing = true;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['changed_at' => 'datetime'];
    }

    public function uniqueIds(): array
    {
        return ['id'];
    }
}
