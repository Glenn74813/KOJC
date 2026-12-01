# Event-day runbook

Print this. Tick each box. Times are suggestions for a 09:00 doors-open event.

## T-14 days
- [ ] Cloud: event, gates, seat groups (capacities reconcile with the approved 75,000 — or override recorded), gate
      access mapping, ticket types, registration form and privacy notice are final.
- [ ] TLS certificate for the on-site names is valid until after the event (renew if < 30 days left).
- [ ] Rehearsal done (see bottom) and issues fixed.

## T-2 days (registration cutoff)
- [ ] Registration closes automatically at the configured cutoff; check **Registrations** for pending/waitlisted.
- [ ] Promote waitlist one last time if capacity freed up.
- [ ] Cloud backup taken.

## T-1 day — set up on site
- [ ] Power, UPS, switch, access points, staff SSID (WPA2/3-Enterprise or long PSK), **no internet required**.
- [ ] Main PC: `docker compose up -d`, `./scripts/status.sh` all running.
- [ ] Backup PC: `docker compose --profile replica up -d`, `./scripts/setup-replica.sh`, replication running.
- [ ] Load the event: `php artisan ems:sync pull <event>` (or import the bundle file from USB).
      Check **Overview**: active tickets match the cloud.
- [ ] `keys/` (walk-in + bundle keys) present on both PCs. **No ticket key on site.**
- [ ] Staff accounts can log in on site; Gate Supervisors have a scanner PIN (Users → Edit).
- [ ] Enroll every phone (Devices → pairing code → gate). Each phone shows its gate and "Tickets on phone ≈ total".
  - Phones can also be enrolled before the event is on the server (Configuration → Devices → Event: "No event yet").
    They show "waiting for an event". After importing the bundle, choose the event and use "Assign all" (then set gates).
- [ ] Test each HID barcode reader in the scanner's Settings → HID test.
- [ ] Thermal printers: set IP in Walk-in kiosk; print a test walk-in ticket and scan it.
- [ ] Live dashboard open on the operations laptop.

## Event day
**T-2 h**
- [ ] Phones charged / on power banks. Open the app on each: SERVER OK, 0 unsynced, gate correct.
- [ ] Devices page: no "stale config", no "lease expired".
- [ ] Hourly: `./scripts/backup.sh` (cron or manually).

**Doors open — watch**
- [ ] Live dashboard: scans per minute per gate, wrong-gate counts, duplicates.
- [ ] Devices page: any phone "offline" > 10 min → walk to it. Scanning still works offline; it uploads later.
- [ ] Open conflicts → supervisor reviews (Reports → Admission conflicts).

## Incidents

| Situation | Action |
|---|---|
| Staff Wi-Fi down | Keep scanning — phones validate offline. Note the time. When Wi-Fi returns, check "unsynced" drops to 0. Watch for duplicate admissions in Reports. |
| One phone lost/stolen | Devices → phone → **Report lost**. It is blocked the moment it reconnects; if it never reconnects it stops scanning when its lease expires (default 12 h). |
| Phone broken | Report lost, enroll a spare with a new pairing code at the same gate. |
| Ticket must be cancelled now | Registration → ticket → Void… Phones receive it within ~15 s while connected. Disconnected phones get it on reconnect. |
| Gate closed / crowding | Gates & seat groups → **Add gate access** → Temporary, with reason and end time. Phones pick it up on next sync (~30 s). |
| Attendee at wrong gate | Phone shows **VALID TICKET — WRONG GATE** and the correct gate. Redirect. Supervisor override only with a reason. |
| **Main PC fails** | 1) On backup PC: `./scripts/promote-replica.sh` (type YES). 2) In the router, move `ems…` and `scan…` DNS names to the backup PC IP **or** on each phone Settings → Use backup server. 3) Admin laptops: reload. 4) Do NOT power the old main back on the network until after the event. |
| Backup PC fails | No impact on scanning. Fix after the event. |
| Clock wrong on a phone | Phone shows "clock is off". Set automatic time; until then it keeps scanning offline. |

## After the event
- [ ] All phones: 0 unsynced (Devices page "Unsynced scans on phones" = 0).
- [ ] Review open conflicts and note decisions.
- [ ] `./scripts/backup.sh` on main PC; copy `backups/` to two USB sticks.
- [ ] With internet: `php artisan ems:sync push <event>` (or export a bundle in Sync and import it on the cloud).
- [ ] Cloud: check check-in counts match the on-site Live dashboard.
- [ ] Revoke all event phones (Devices → Revoke) or let leases expire. Wipe kiosk browsers.
- [ ] Shut down; store the PCs encrypted/locked (they contain personal data — RA 10173).

## Rehearsal (before the main event)
Simulate with the pilot: disconnected phones, simultaneous scans of the same ticket on two phones, duplicate tickets,
wrong-gate tickets, revoked tickets, a lost device, a main-PC failover, and the post-event sync. Record timings.
