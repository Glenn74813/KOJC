<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Model;

/** Reusable registration form (settings, privacy notice, custom fields). Copied into an event when chosen. */
class FormTemplate extends Model
{
    use Syncable;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['requires_approval' => 'boolean', 'waitlist_enabled' => 'boolean', 'email_required' => 'boolean', 'selfie_required' => 'boolean'];
    }

    public function fields()
    {
        return $this->hasMany(FormTemplateField::class)->orderBy('sort_order');
    }
}
