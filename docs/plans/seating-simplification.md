# Plan: one module for zones, seats and gates

Status: **built** (migration `2026_12_05_000001_simplify_seating`, `App\Actions\Setup\EventSeating`, Configuration → Venues & seating, Event → Seating). Tests: `tests/Feature/Admin/SeatingModuleTest.php`.

## The problem

Today one idea is spread over five places, with four names for overlapping things:

| Where | What you configure there |
|---|---|
| Configuration → Venues, zones & gates | zones (seats), gates (each in a zone) |
| Configuration → Seating plans | seat groups (in a zone, with seats), which gates admit each group, ticket types |
| Event → Seating & gates | the event's own copy: seat groups, gate on/off, gate access mapping, temporary access, ticket types |
| Event → Registration form | "ticket type issued" |
| Event → Walk-in kiosk | needs a "walk-in ticket type" and a seat group with walk-ins on |

"Zone" and "seat group" are the same thing in practice (every real setup has one seat group per zone), and the gate
mapping only repeats what the venue already says (a gate belongs to a zone). Ticket types only point at a seat group.

## The new model: a zone is a section, with its seats and its gates

```
Venue (approved capacity)
 └─ Zone  = a seating section: seats + gates        ← configured ONCE, in Configuration → Venues & seating
     └─ Gate (entry / entry+exit / exit / checkpoint)

Event at that venue
 └─ uses every zone automatically; per zone it only decides:
      on/off for this event · seats for this event (≤ zone seats) · walk-ins yes/no · gates on/off
```

Users never see "seat group", "gate access mapping", "seating plan" or "ticket type" again.

### What the user does

**Configuration → Venues & seating** is one module with four submodules (tabs). Every submodule is a list with an
**Add** button at the top and **Edit** / **Delete** buttons on every row; Add and Edit open the same form in a side
panel. Zones, Seats and Gates have a **Venue** filter (and Seats/Gates a **Zone** filter), remembered between tabs.

| Submodule | List shows | Add / Edit form | Delete |
|---|---|---|---|
| **Venues** | name, address, approved capacity, seats used by zones, zones, gates | name, address, approved capacity | only a venue without events; otherwise blocked with the reason |
| **Zones** | venue, code, name, seating (numbered / free), seats, gates, events using it | venue, code, name, description, seating mode; **seats** for a free-seating zone (a numbered zone's seats are counted from the Seats tab) | only if no gates, seats with tickets, or sessions use it |
| **Seats** | per zone: seat label, number, status (available / blocked + reason), ticket holder per event if issued; search by number; paged | **Add seats** (a range: from–to number, e.g. 1–44,200, in one go), **Edit seat** (label, status, reason), bulk **block / unblock / delete** a range | a seat never ticketed is deleted; a seat with tickets can only be blocked |
| **Gates** | venue, zone, code, name, type, location, status, events | venue, zone, code, name, type, location, status | only a gate never used (no scans, devices or tickets); otherwise switch it off |

Rules shown on the forms (and enforced by the server): zones' seats ≤ the venue's approved capacity; a numbered
zone's seats = its available seats; a gate belongs to one zone. Numbered zones only appear in the Seats tab; a free-
seating zone shows "Free seating — no seat numbers" there with a link to switch it to numbered.

**Event → Seating** (replaces "Seating & gates", one table):

| Zone | For this event | Seats | Walk-ins | Issued / checked in / left | Gates |
|---|---|---|---|---|---|
| GA – General Admission | ✓ | 44,200 of 44,200 | ✓ | 1,200 / 0 / 43,000 | G7 ● G8 ● G9 ● G10 ● (click = off for this event) |
| VIP – VIP Section | ✓ | 300 of 500 | – | … | G1 ● C1 ● |

Below it, a small **Emergency gate change** box: "Let [zone] in through [gate] from [time] to [time], reason …" (audited,
shown in a list with *End now*). This is the only place a gate can admit another zone, and only for a time window —
what the spec's "temporary reassignment for emergencies" asks for (today this can't cross zones at all).

**Event → Registration form**: "Ticket type issued" becomes **"Seat online registrations in: [zone]"**.

**Walk-in kiosk**: staff pick a zone among those with walk-ins on. No "walk-in ticket type" error any more.

**CSV import**: column `zone_code` (old `seat_group_code` still accepted; `ticket_type_code` ignored).

**New event**: choosing the venue creates the event's seating from its zones immediately (all zones on, seats = zone
seats, walk-ins off — switch them on per zone). The seating-plan picker disappears.

## Seat numbers: numbered zones and free seating

Each zone has a **Seating** setting (Zones tab):

* **Numbered seats** — the zone's seats are real records in the Seats tab: added as a range (GA: 1 – 44,200), each
  editable (its label, e.g. "GA-01234"; status available / **blocked** with a reason such as "broken chair",
  "camera platform"). Blocked seats are never sold. Every ticket in the zone gets one seat, printed as
  **Seat GA-01234**.
* **Free seating** — no seat records; the zone just has a number of seats, and the ticket says "GA – free seating".

How numbers are given out (automatic; staff never type them):

* **In order**: the first available seat, then the next available one, … (blocked or deleted seats are skipped). A registration's group (leader + members) gets **consecutive
  seats** (1201, 1202, 1203), so families sit together. Walk-ins and CSV imports work the same way.
* **Fewer seats for an event**: if an event offers 30,000 of GA's 44,200 seats, it uses the first 30,000 available seats.
* **Blocking a seat after it was ticketed** is allowed for future events only; for an open event the seat list warns
  which ticket holds it (move that ticket first).
* **Cancelled / voided tickets** free their seat. Freed seats are given out again only after the last number is
  reached (so numbers stay in order for as long as possible); a seat is never held by two active tickets
  (database-enforced).
* **Moving a ticket to another zone** gives it a seat there (or none, if that zone is free seating); the old seat is
  freed. Re-issuing a QR keeps the seat.
* **Changing a zone between numbered and free** applies to events that have no tickets in that zone yet. Events that
  already issued tickets there keep their mode (the page says so), so printed tickets never become wrong.

Where the seat number shows: the event's ticket list and search (find a ticket by seat), the ticket page, email, PDF
ticket / receipt / wristband / badge, the thermal kiosk ticket, the registration confirmation, and **on the scanner's
green ADMIT screen** ("GA · Seat 01234") so ushers can direct people. Reports add "seats numbered / free" per zone.

Inside: `venue_zones.seat_numbering` (`numbered` | `free`); new table **`venue_seats`** (venue_zone_id, number,
label, status, block_reason; unique per zone) — ~75,000 small rows for the arena, created in one batch by "Add seats".
The sync copies the mode to `seat_groups.numbered`. Tickets get **`tickets.venue_seat_id`** (unique per event while the
ticket is active, database-enforced). Allocation runs inside the same row-locked transaction that reserves capacity:
take the next available seats after the seat group's cursor (`seat_groups.seat_cursor`, an index range read, so it stays
fast at 75,000), wrapping to freed seats only at the end. The device ticket feed gains a `seat` column (the feed already
sends column names, so older scanner data keeps working); the QR format does not change.

## How it works inside (so nothing else breaks)

The scanner, QR codes, sync and reports keep using `seat_groups`, `seat_group_gate_access` and `ticket_types` — they
become **derived data the system maintains**, not things users edit:

1. **`EventSeating::sync(event)`** (replaces `VenueGateSync` and `SeatingPlanApplier`), run on event create, and for
   every open event of a venue when a zone or gate changes:
   * one seat group per zone (`unique(event_id, venue_zone_id)`), code/name copied from the zone;
   * seats follow the zone unless the event set its own number (new `seat_groups.follows_zone` flag);
   * gate access = the zone's gates that are on, except exit-only gates (the scanner records exits at any gate);
     one primary per zone (the first entry gate in gate order) — printed tickets are still spread over all entry gates;
   * temporary (emergency) rows are left alone;
   * two hidden ticket types per event: `REG` and `WALKIN` (kept because the walk-in key and reports use them).
   Bumps the scanner config version only when something changed.
2. **Printed gate**: `SeatGroup::ticketGate` skips checkpoints too (today only exits). When a gate moves to another
   zone or is switched off, unscanned tickets that show it get a new printed gate of their zone; the confirm dialog says
   how many ("312 tickets of BOXING show G3; they will show another GA gate").
3. **Zone seats change**: events following the zone follow; an event can't go below what it already issued (clear
   message naming the event). The "zone can't shrink below seat groups" rule becomes "below tickets issued".
4. **Registration**: `registration_forms.seat_group_id` (new) → approve/waitlist promotion use it; falls back to the
   biggest zone that is on. `registrationProblems()` checks "the chosen zone is on and has seats".
5. **Re-entry**: per ticket-type override is dropped from the UI; the event's re-entry policy applies (scanner code
   unchanged; the field stays null).
6. **Emergency gate change**: `GateAccessManager::grant` allows another zone's gate only for a temporary row
   (time window + reason required, audited); permanent rows are only written by the sync.

### Migration of existing data

* Each event: keep one seat group per zone. Extra groups in the same zone **without tickets** are deleted; if a zone has
  two groups **with tickets** the migration stops and names them (none exist in your data — every event has one group
  per zone).
* Permanent access rows are rebuilt from the zones' gates; temporary rows kept.
* Ticket types kept for existing tickets; `REG`/`WALKIN` created where missing; forms get `seat_group_id` from their old
  ticket type's default group.
* Seating plan tables, `events.seating_plan_id`, the Seating plans pages/routes/sync entries are removed.
  (Form templates stay.)

## What is removed

* Configuration → **Seating plans** (module, pages, tables).
* On the event: seat group create/edit forms, "Create seat groups from zones", gate access mapping, primary-gate
  picker, ticket types section, seating-plan picker.
* Event create: seating-plan select.

## Work, in order

1. **Data + sync** — migration (unique zone per event, `follows_zone`, `registration_forms.seat_group_id`,
   `venue_zones.seat_numbering`, `venue_seats`, `tickets.venue_seat_id`, drop plan tables), `EventSeating::sync`, hooks from venue zone/gate changes and event create. Pest tests for: derive groups and
   access, zone seat change, gate move/switch-off reprinting, emergency cross-zone window, migration refusal case.
2. **Flows** — approve/waitlist/admin-add use the form's zone; kiosk zones; CSV `zone_code`; ticket "move to another
   zone"; registration problems. **Seat numbers**: allocation with capacity, consecutive seats per group, freeing and
   re-use, mode switch rules; Pest tests incl. concurrent issuing never giving one seat twice.
3. **Screens** — Venues & seating module with its four submodules (Venues, Zones, Seats, Gates), each a list with
   Add / Edit / Delete, filters, side-panel forms, range add / bulk block for seats; new event Seating page (one table +
   emergency box); form page zone select; kiosk and import wording; event create/show; remove plan pages and nav
   entries. Seat number on ticket list/search, ticket page, email, PDFs, kiosk print, confirmation page.
   **Scanner**: seat number on the result screen and in ticket lookup (ticket feed `seat_no` column; Vitest).
4. **Demo data, docs, tests** — seeder (zones+gates only), test Scenario gets one group per zone (UB becomes its own
   zone), docs (`docs/00-plan.md` mapping note, runbook), full Pest + Vitest + type check + build.
5. **Check in the browser** — venue page, new event, Seating tab (seats, walk-ins, gate off, emergency change),
   registration, kiosk ticket, scanner wrong-gate/override; then reset demo data (only with your OK).

Scanner app: admission logic unchanged (it works from the derived data); it only learns to show the seat number.

## Decisions to confirm

1. **One seat section per zone.** To split a big zone (e.g. GA North / GA South with their own gates), you make two
   zones. *(Recommended — it is what "zone" means to staff.)*
2. **Ticket types disappear from the screens**, including the per-type re-entry override; the event's re-entry policy
   applies to everyone. *(Recommended — nothing in the spec needs ticket types; they can return later for vendor passes.)*
3. **Walk-ins default off per zone** on new events (switch on where the kiosk should sell).
4. **Seat numbers are one running number per zone** (GA-00001 … GA-44200), not rows and seats (Row A, Seat 12). Each
   seat's label can still be edited, and rows/blocks can be added later on top of the same records. *(Recommended for now.)*
5. **Seating plans module is removed** rather than kept for "seat counts per event" presets; per-event seat numbers are
   set on the event's Seating tab.
6. **Seats are real records** (so each can be edited, blocked or deleted), created as ranges, rather than just a count.
