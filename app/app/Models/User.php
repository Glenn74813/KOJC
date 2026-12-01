<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable, Syncable;

    protected $fillable = ['name', 'email', 'phone', 'status', 'password', 'email_verified_at'];

    protected $hidden = ['password', 'remember_token', 'scanner_pin_hash', 'scanner_pin_salt'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function hasScannerPin(): bool
    {
        return $this->scanner_pin_hash !== null;
    }
}
