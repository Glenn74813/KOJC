<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Model;

class RegistrationFormField extends Model
{
    use Syncable;

    public const TYPES = ['text', 'textarea', 'select', 'date', 'number', 'checkbox'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['options' => 'array', 'is_required' => 'boolean', 'is_sensitive' => 'boolean'];
    }

    public function form()
    {
        return $this->belongsTo(RegistrationForm::class, 'form_id');
    }
}
