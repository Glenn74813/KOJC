<?php

namespace App\Actions\Setup;

use App\Models\Event;
use App\Models\VenueGate;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * Removes a gate from a venue (and its copies in the venue's events). Tickets printed with the gate move to another
 * entry gate of the same zone. Refused while the removal would lose information or strand people:
 * scan history at the gate, phones assigned to it, or tickets with no other entry gate in their zone.
 */
class RemoveVenueGate
{
    public function __construct(private EventSeating $seating, private AuditLogger $audit) {}

    /** Why the gate cannot be removed from its venue, or null when it can. */
    public function blocker(VenueGate $gate): ?string
    {
        $gate->loadMissing('venue:id,name', 'zone:id,code,name');
        $where = "{$gate->gate_code} at {$gate->venue->name}";
        $copies = $this->copies($gate);
        if (DB::table('checkin_events')->whereIn('scanned_gate_id', $copies)->exists()) {
            return "Gate {$where} has scan records. Switch it off (Inactive in Gate assignment) instead, so the records keep their gate.";
        }
        $phones = DB::table('scanner_device_assignments')->whereIn('gate_id', $copies)->where('status', 'active')->count();
        if ($phones) {
            return "{$phones} phone(s) are assigned to gate {$where}. Move them to another gate in Devices first.";
        }
        $tickets = $this->ticketCount($copies);
        $otherEntry = VenueGate::where('venue_id', $gate->venue_id)->where('venue_zone_id', $gate->venue_zone_id)
            ->whereKeyNot($gate->id)->get()
            ->contains(fn (VenueGate $g) => $g->status === 'active' && in_array($g->gate_type, ['entry', 'entry_exit'], true));
        if ($tickets && ! $otherEntry) {
            $zone = $gate->zone ? "{$gate->zone->code} – {$gate->zone->name}" : 'its zone';

            return "Gate {$where} is the only open entry gate of {$zone}, and {$tickets} ticket(s) show it. Assign another entry gate to that zone first.";
        }

        return null;
    }

    /** Removes the gate from its venue; returns how many tickets now show another gate. Call blocker() first. */
    public function remove(VenueGate $gate): int
    {
        $copies = $this->copies($gate);
        $moved = $this->ticketCount($copies);
        DB::transaction(function () use ($gate, $copies) {
            // Closing the copies first lets the seating rules re-print those tickets with another gate of the zone.
            DB::table('event_gates')->whereIn('id', $copies)->update(['status' => 'inactive', 'updated_at' => now()]);
            $eventIds = DB::table('event_gates')->whereIn('id', $copies)->distinct()->pluck('event_id');
            foreach (Event::whereIn('id', $eventIds)->get() as $event) {
                $this->seating->fixPrintedGates($event);
            }
            DB::table('seat_group_gate_access')->whereIn('gate_id', $copies)->delete();
            DB::table('event_gates')->whereIn('id', $copies)->delete();
            $this->audit->log('venue_gate.unassigned', $gate, $gate->only(['gate_code', 'name']));
            $gate->delete();
        });
        $this->seating->syncVenue($gate->venue_id);

        return $moved;
    }

    private function copies(VenueGate $gate): array
    {
        return DB::table('event_gates')->where('venue_gate_id', $gate->id)->pluck('id')->all();
    }

    private function ticketCount(array $copies): int
    {
        return $copies ? DB::table('tickets')->whereIn('assigned_gate_id', $copies)->where('status', 'active')->count() : 0;
    }
}
