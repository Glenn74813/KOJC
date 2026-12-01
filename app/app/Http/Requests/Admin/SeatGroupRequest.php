<?php

namespace App\Http\Requests\Admin;

use App\Actions\Setup\ZoneCapacity;
use App\Models\SeatGroupGateAccess;
use App\Models\VenueZone;
use Closure;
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
            // Every seat group sits in one zone of the event's venue.
            'venue_zone_id' => ['required', Rule::exists('venue_zones', 'id')->where('venue_id', $event->venue_id),
                function (string $attr, mixed $value, Closure $fail) use ($group) {
                    // Changing zone must not leave gate mappings that point into another zone.
                    if ($group && $value !== $group->venue_zone_id && SeatGroupGateAccess::where('seat_group_id', $group->id)
                        ->whereNull('effective_until')->whereHas('gate', fn ($q) => $q->where('venue_zone_id', '!=', $value))->exists()) {
                        $fail('This seat group is mapped to gates of its current zone. End those gate mappings first.');
                    }
                }],
            // Capacity can never go below what is already allocated, nor above the seats left in the zone.
            'capacity' => ['required', 'integer', 'min:'.max(0, (int) $group?->allocated_count), 'max:1000000',
                function (string $attr, mixed $value, Closure $fail) use ($event, $group) {
                    $zone = VenueZone::find($this->input('venue_zone_id'));
                    if (! $zone || $this->input('status', 'active') !== 'active') {
                        return;
                    }
                    $left = max(0, $zone->capacity - ZoneCapacity::eventUsage($zone->id, $event->id, $group?->id));
                    if ((int) $value > $left) {
                        $fail("Zone {$zone->code} has ".number_format($zone->capacity)." seats and only {$left} are left. Change zone seats on the Venues page.");
                    }
                }],
            'allow_walkin' => ['boolean'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ];
    }

    public function messages(): array
    {
        return [
            'capacity.min' => 'Capacity cannot be lower than the :min tickets already allocated.',
            'venue_zone_id.required' => 'Choose the zone this seat group is in.',
        ];
    }
}
