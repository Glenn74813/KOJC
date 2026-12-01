<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Model;

class FormTemplateField extends Model
{
    use Syncable;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['options' => 'array', 'is_required' => 'boolean', 'is_sensitive' => 'boolean'];
    }
}
