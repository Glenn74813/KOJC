<?php

namespace App\Http\Requests\Admin;

use App\Models\EventGate;
use App\Models\SeatGroupGateAccess;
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
            // Every gate belongs to one zone of the venue and only admits seat groups of that zone.
            'venue_zone_id' => ['required', Rule::exists('venue_zones', 'id')->where('venue_id', $event->venue_id),
                function (string $attr, mixed $value, \Closure $fail) {
                    $gate = $this->route('gate');
                    if ($gate && $value !== $gate->venue_zone_id && SeatGroupGateAccess::where('gate_id', $gate->id)
                        ->whereNull('effective_until')->whereHas('seatGroup', fn ($q) => $q->where('venue_zone_id', '!=', $value))->exists()) {
                        $fail('Seat groups of the current zone are mapped to this gate. End those gate mappings first.');
                    }
                }],
        ];
    }

    public function messages(): array
    {
        return ['venue_zone_id.required' => 'Choose the zone this gate serves.'];
    }
}
