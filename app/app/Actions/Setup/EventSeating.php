<?php

namespace App\Actions\Setup;

use App\Models\Event;
use App\Models\EventGate;
use App\Models\SeatGroup;
use App\Models\SeatGroupGateAccess;
use App\Models\Ticket;
use App\Models\TicketType;
use App\Models\Venue;
use App\Models\VenueZone;
use Illuminate\Support\Facades\DB;

/**
 * Keeps an event's seating in step with its venue (docs/plans/seating-simplification.md).
 * Users configure zones (seats, numbered or free) and gates on the venue only. For every event that is
 * not closed this maintains, as derived data the scanners, QR codes and reports use:
 *  - event_gates: a copy of each venue gate (an event may switch its copy off),
 *  - seat_groups: exactly one per zone, seats following the zone unless the event set its own number,
 *  - seat_group_gate_access: the zone's gates except exit-only ones, primary = first entry gate;
 *    temporary (emergency) rows, which have an end time, are never touched,
 *  - ticket_types: a hidden REG and WALKIN type.
 */
class EventSeating
{
    private const PALETTE = ['#0800b5', '#d80100', '#ca8a04', '#16a34a', '#7c3aed', '#0891b2', '#db2777', '#475569'];

    /** @return bool whether anything changed (the scanner config version is bumped if so) */
    public function sync(Event $event): bool
    {
        if (in_array($event->status, ['closed', 'archived'], true)) {
            return false;
        }

        return DB::transaction(function () use ($event) {
            $changed = $this->syncGates($event);
            $zones = VenueZone::where('venue_id', $event->venue_id)->orderBy('code')->get();
            $groups = SeatGroup::where('event_id', $event->id)->get();
            $byZone = $groups->whereNotNull('venue_zone_id')->keyBy('venue_zone_id');

            foreach ($zones->values() as $i => $zone) {
                $seats = self::zoneSeats($zone);
                $group = $byZone->get($zone->id)
                    // a group made before zones were required: link it instead of duplicating its code
                    ?? $groups->first(fn ($g) => $g->venue_zone_id === null && $g->code === $zone->code);
                if (! $group) {
                    $group = new SeatGroup([
                        'event_id' => $event->id, 'allow_walkin' => false, 'allow_online' => true, 'status' => 'active', 'follows_zone' => true,
                        'color' => self::PALETTE[$i % count(self::PALETTE)], 'allocated_count' => 0,
                    ]);
                }
                $group->fill(['venue_zone_id' => $zone->id, 'code' => $zone->code, 'name' => $zone->name, 'sort_order' => $i + 1]);
                if (! $group->exists || $group->follows_zone) {
                    $group->capacity = max($seats, (int) $group->allocated_count);
                } elseif ($group->capacity > $seats) {
                    $group->capacity = max($seats, (int) $group->allocated_count);
                }
                // Printed tickets must never become wrong: the mode only changes while the zone has no tickets.
                if (! $group->exists || ! Ticket::where('seat_group_id', $group->id)->exists()) {
                    $group->numbered = $zone->isNumbered();
                }
                if (! $group->exists || $group->isDirty()) {
                    $group->save();
                    $changed = true;
                }
                $changed = $this->syncAccess($event, $group, $zone) || $changed;
            }

            // Groups of zones that no longer exist: remove them when unused (zone deletion is refused otherwise).
            foreach (SeatGroup::where('event_id', $event->id)->whereNotIn('venue_zone_id', $zones->pluck('id'))->get() as $orphan) {
                if (! Ticket::where('seat_group_id', $orphan->id)->exists()) {
                    self::deleteGroup($orphan);
                    $changed = true;
                }
            }

            $changed = $this->syncTicketTypes($event) || $changed;
            if ($changed) {
                $event->bumpConfigVersion();
            }
            $this->fixPrintedGates($event);

            return $changed;
        });
    }

    /** Re-sync every event at the venue that is still being prepared or running. */
    public function syncVenue(Venue|string $venue): void
    {
        $venueId = $venue instanceof Venue ? $venue->id : $venue;
        foreach (Event::where('venue_id', $venueId)->whereNotIn('status', ['closed', 'archived'])->get() as $event) {
            $this->sync($event);
        }
    }

    /** Seats of a zone: its available seat records if numbered, else its seat count. */
    public static function zoneSeats(VenueZone $zone): int
    {
        return $zone->isNumbered()
            ? $zone->seats()->where('status', 'available')->count()
            : (int) $zone->capacity;
    }

    public static function deleteGroup(SeatGroup $group): void
    {
        SeatGroupGateAccess::where('seat_group_id', $group->id)->delete();
        TicketType::where('default_seat_group_id', $group->id)->update(['default_seat_group_id' => null]);
        $group->delete();
    }

    /**
     * Tickets whose printed gate no longer admits them (switched off, moved to another zone, now an exit or a
     * checkpoint) get another entry gate of their zone. Scanners admit at any gate of the zone either way;
     * this only keeps the "Enter at" line on tickets, emails and reprints right.
     *
     * @return int tickets changed
     */
    public function fixPrintedGates(Event $event): int
    {
        // Stale: the printed gate is off, an exit/checkpoint, or in another zone; or no gate was printed at all
        // (the zone had no open entry gate then) and the zone has one now.
        $stale = DB::table('tickets as t')
            ->leftJoin('event_gates as g', 'g.id', '=', 't.assigned_gate_id')
            ->join('seat_groups as s', 's.id', '=', 't.seat_group_id')
            ->leftJoin('attendees as a', 'a.id', '=', 't.attendee_id')
            ->where('t.event_id', $event->id)->where('t.status', 'active')
            ->where(fn ($q) => $q->whereNull('g.id')->orWhere('g.status', '!=', 'active')->orWhereNotIn('g.gate_type', ['entry', 'entry_exit'])
                ->orWhereColumn('g.venue_zone_id', '!=', 's.venue_zone_id')->orWhereNull('g.venue_zone_id'))
            ->orderBy('t.id')
            ->get(['t.id', 't.seat_group_id', 't.assigned_gate_id', 'a.registration_id']);
        if ($stale->isEmpty()) {
            return 0;
        }

        // Each zone's open entry gates, once per zone (not once per ticket: a zone can hold 40,000 tickets).
        $gatesByGroup = SeatGroup::whereIn('id', $stale->pluck('seat_group_id')->unique())->get()
            ->mapWithKeys(fn (SeatGroup $g) => [$g->id => $g->printableGates()->pluck('id')->values()->all()]);
        // People registered together keep the gate their other (still valid) tickets show.
        $shared = DB::table('tickets as t')->join('attendees as a', 'a.id', '=', 't.attendee_id')
            ->where('t.event_id', $event->id)->where('t.status', 'active')->whereNotNull('t.assigned_gate_id')
            ->whereIn('a.registration_id', $stale->pluck('registration_id')->filter()->unique())
            ->whereNotIn('t.id', $stale->pluck('id'))
            ->get(['a.registration_id', 't.seat_group_id', 't.assigned_gate_id'])
            ->mapWithKeys(fn ($r) => [$r->registration_id.'|'.$r->seat_group_id => $r->assigned_gate_id])->all();

        $byGate = [];
        $slot = [];
        foreach ($stale as $row) {
            $gates = $gatesByGroup[$row->seat_group_id] ?? [];
            $key = $row->registration_id ? $row->registration_id.'|'.$row->seat_group_id : null;
            if (! $gates) {
                $gate = null;
            } elseif ($key && isset($shared[$key]) && in_array($shared[$key], $gates, true)) {
                $gate = $shared[$key];
            } else {
                $n = $slot[$row->seat_group_id] = ($slot[$row->seat_group_id] ?? 0) + 1;
                $gate = $gates[($n - 1) % count($gates)];
                if ($key) {
                    $shared[$key] = $gate;
                }
            }
            if ($gate !== $row->assigned_gate_id) {
                $byGate[$gate ?? ''][] = $row->id;
            }
        }

        $changed = 0;
        foreach ($byGate as $gate => $ids) {
            foreach (array_chunk($ids, 1000) as $chunk) {
                $changed += DB::table('tickets')->whereIn('id', $chunk)->update(['assigned_gate_id' => $gate === '' ? null : $gate, 'updated_at' => now()]);
            }
        }

        return $changed;
    }

    private function syncGates(Event $event): bool
    {
        $changed = false;
        $existing = EventGate::where('event_id', $event->id)->get();
        $byVenueGate = $existing->whereNotNull('venue_gate_id')->keyBy('venue_gate_id');
        foreach ($event->venue->gates()->get() as $vg) {
            $copy = [
                'gate_code' => $vg->gate_code, 'name' => $vg->name, 'location_description' => $vg->location_description,
                'gate_type' => $vg->gate_type, 'venue_zone_id' => $vg->venue_zone_id, 'sort_order' => $vg->sort_order, 'venue_gate_id' => $vg->id,
            ];
            $gate = $byVenueGate->get($vg->id)
                ?? $existing->first(fn ($g) => $g->venue_gate_id === null && $g->gate_code === $vg->gate_code);
            if (! $gate) {
                EventGate::create($copy + ['event_id' => $event->id, 'status' => $vg->status]);
                $changed = true;

                continue;
            }
            if ($vg->status !== 'active') {
                $copy['status'] = 'inactive'; // off at the venue = off for every event
            }
            $gate->fill($copy);
            if ($gate->isDirty()) {
                $gate->save();
                $changed = true;
            }
        }

        return $changed;
    }

    private function syncAccess(Event $event, SeatGroup $group, VenueZone $zone): bool
    {
        $gates = EventGate::where('event_id', $event->id)->where('venue_zone_id', $zone->id)
            ->where('gate_type', '!=', 'exit')->orderBy('sort_order')->orderBy('gate_code')->get();
        $entry = $gates->whereIn('gate_type', ['entry', 'entry_exit']);
        $primary = ($entry->firstWhere('status', 'active') ?? $entry->first())?->id;
        $changed = false;

        $permanent = SeatGroupGateAccess::where('seat_group_id', $group->id)->whereNull('effective_until')->get();
        foreach ($permanent as $row) {
            if (! $gates->contains('id', $row->gate_id)) {
                $row->delete();
                $changed = true;
            }
        }
        $permanent = $permanent->filter(fn ($r) => $gates->contains('id', $r->gate_id))->keyBy('gate_id');
        // Clear wrong primaries first: at most one open-ended primary may exist (unique primary_guard).
        foreach ($permanent as $row) {
            if ($row->is_primary && $row->gate_id !== $primary) {
                $row->update(['is_primary' => false]);
                $changed = true;
            }
        }
        foreach ($gates as $gate) {
            $row = $permanent->get($gate->id);
            if (! $row) {
                SeatGroupGateAccess::create(['seat_group_id' => $group->id, 'gate_id' => $gate->id, 'is_primary' => $gate->id === $primary]);
                $changed = true;
            } elseif ($gate->id === $primary && ! $row->is_primary) {
                $row->update(['is_primary' => true]);
                $changed = true;
            }
        }

        return $changed;
    }

    private function syncTicketTypes(Event $event): bool
    {
        $changed = false;
        $main = $event->registrationSeatGroup();
        $walkinGroup = SeatGroup::where('event_id', $event->id)->where('status', 'active')->where('allow_walkin', true)
            ->orderBy('sort_order')->first() ?? $main;

        $reg = TicketType::where('event_id', $event->id)->where('code', 'REG')->first()
            ?? TicketType::where('event_id', $event->id)->where('is_walkin', false)->orderBy('created_at')->first();
        if (! $reg) {
            TicketType::create(['event_id' => $event->id, 'code' => 'REG', 'name' => 'Registration', 'default_seat_group_id' => $main?->id]);
            $changed = true;
        } elseif ($main && $reg->default_seat_group_id !== $main->id && ! $this->activeGroup($reg->default_seat_group_id)) {
            $reg->update(['default_seat_group_id' => $main->id]);
            $changed = true;
        }

        $walkin = TicketType::where('event_id', $event->id)->where('is_walkin', true)->orderBy('created_at')->first();
        if (! $walkin) {
            $code = TicketType::where('event_id', $event->id)->where('code', 'WALKIN')->exists() ? 'WALKIN2' : 'WALKIN';
            TicketType::create(['event_id' => $event->id, 'code' => $code, 'name' => 'Walk-in', 'is_walkin' => true, 'default_seat_group_id' => $walkinGroup?->id]);
            $changed = true;
        } elseif ($walkinGroup && $walkin->default_seat_group_id !== $walkinGroup->id && ! $this->activeGroup($walkin->default_seat_group_id)) {
            $walkin->update(['default_seat_group_id' => $walkinGroup->id]);
            $changed = true;
        }

        return $changed;
    }

    private function activeGroup(?string $id): bool
    {
        return $id !== null && SeatGroup::whereKey($id)->where('status', 'active')->exists();
    }
}
