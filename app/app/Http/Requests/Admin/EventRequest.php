<?php

namespace App\Http\Requests\Admin;

use App\Models\Event;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class EventRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->route('event') ? $this->user()->can('update', $this->route('event')) : $this->user()->can('create', Event::class);
    }

    public function rules(): array
    {
        $id = $this->route('event')?->id;

        return [
            'venue_id' => ['required', 'exists:venues,id'],
            'name' => ['required', 'string', 'max:200'],
            'slug' => ['required', 'alpha_dash', 'max:100', Rule::unique('events', 'slug')->ignore($id)],
            'description' => ['nullable', 'string', 'max:5000'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'status' => ['required', Rule::in(Event::STATUSES)],
            'approved_capacity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'registration_opens_at' => ['nullable', 'date'],
            'registration_closes_at' => ['nullable', 'date', 'after_or_equal:registration_opens_at'],
            'reentry_policy' => ['required', Rule::in(Event::REENTRY_POLICIES)],
            'duplicate_window_seconds' => ['required', 'integer', 'min:0', 'max:3600'],
            'device_lease_hours' => ['required', 'integer', 'min:1', 'max:168'],
            'capacity_override' => ['boolean'],
            'capacity_override_reason' => ['nullable', 'required_if:capacity_override,true', 'string', 'max:500'],
        ];
    }
}
