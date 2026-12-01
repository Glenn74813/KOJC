<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use App\Support\BlindIndex;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Personal data is encrypted at rest (RA 10173). Phone and email also get a
 * keyed blind index so they can be searched without decrypting every row.
 */
class Attendee extends Model
{
    use HasFactory, Syncable;

    protected $guarded = [];

    protected $hidden = ['phone_bidx', 'email_bidx'];

    protected function casts(): array
    {
        return [
            'phone' => 'encrypted',
            'email' => 'encrypted',
            'custom_fields' => 'encrypted:array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Attendee $a) {
            $a->search_name = Str::lower(trim($a->first_name.' '.$a->last_name));
            if ($a->isDirty('phone')) {
                $a->phone = $a->phone ? PhoneNumber::normalize($a->phone) ?? $a->phone : null;
                $a->phone_bidx = BlindIndex::phone($a->phone);
            }
            if ($a->isDirty('email')) {
                $a->email = $a->email ? Str::lower(trim($a->email)) : null;
                $a->email_bidx = BlindIndex::email($a->email);
            }
        });
    }

    public function fullName(): string
    {
        return $this->first_name.' '.$this->last_name;
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function registration()
    {
        return $this->belongsTo(Registration::class);
    }

    public function tickets()
    {
        return $this->hasMany(Ticket::class);
    }
}
