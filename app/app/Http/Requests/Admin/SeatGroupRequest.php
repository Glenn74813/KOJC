<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SeatGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('configureGates', $this->route('event'));
    }

    public function rules(): array
    {
        $event = $this->route('event');
        $group = $this->route('seatGroup');

        return [
            'code' => ['required', 'string', 'max:30', Rule::unique('seat_groups')->where('event_id', $event->id)->ignore($group?->id)],
            'name' => ['required', 'string', 'max:120'],
            'color' => ['nullable', 'string', 'max:20'],
            // Capacity can never go below what is already allocated.
            'capacity' => ['required', 'integer', 'min:'.max(0, (int) $group?->allocated_count), 'max:1000000'],
            'allow_walkin' => ['boolean'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
            'venue_zone_id' => ['nullable', 'exists:venue_zones,id'],
        ];
    }

    public function messages(): array
    {
        return ['capacity.min' => 'Capacity cannot be lower than the :min tickets already allocated.'];
    }
}
