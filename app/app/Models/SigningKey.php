<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Model;

class SigningKey extends Model
{
    use Syncable;

    public const PURPOSES = ['ticket', 'walkin', 'bundle'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['activated_at' => 'datetime', 'retired_at' => 'datetime'];
    }
}
