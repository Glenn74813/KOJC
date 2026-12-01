<?php

namespace App\Http\Requests\Admin;

use App\Models\EventGate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('configureGates', $this->route('event'));
    }

    public function rules(): array
    {
        $event = $this->route('event');

        return [
            'gate_code' => ['required', 'string', 'max:30', Rule::unique('event_gates')->where('event_id', $event->id)->ignore($this->route('gate')?->id)],
            'name' => ['required', 'string', 'max:120'],
            'location_description' => ['nullable', 'string', 'max:255'],
            'gate_type' => ['required', Rule::in(EventGate::TYPES)],
            'status' => ['required', Rule::in(['active', 'inactive'])],
            'venue_zone_id' => ['nullable', 'exists:venue_zones,id'],
        ];
    }
}
