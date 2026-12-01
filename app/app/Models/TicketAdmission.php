<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TicketAdmission extends Model
{
    const CREATED_AT = null;

    protected $primaryKey = 'ticket_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['first_admitted_at' => 'datetime', 'last_event_at' => 'datetime'];
    }
}
