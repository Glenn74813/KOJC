<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Model;

class RegistrationForm extends Model
{
    use Syncable;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['requires_approval' => 'boolean', 'waitlist_enabled' => 'boolean', 'email_required' => 'boolean'];
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function ticketType()
    {
        return $this->belongsTo(TicketType::class);
    }

    public function fields()
    {
        return $this->hasMany(RegistrationFormField::class, 'form_id')->orderBy('sort_order');
    }
}
