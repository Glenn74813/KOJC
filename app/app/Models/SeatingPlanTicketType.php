<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Model;

class SeatingPlanTicketType extends Model
{
    use Syncable;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_walkin' => 'boolean', 'reentry_allowed' => 'boolean'];
    }

    public function defaultGroup()
    {
        return $this->belongsTo(SeatingPlanGroup::class, 'default_group_id');
    }
}
