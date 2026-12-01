# Build: KOJC Event Management System (EMS)

## Context

You are helping me build an **Event Management System (EMS)** for a 75,000-seat indoor arena in Davao City, Philippines. The main target is a large event on **December 20, 2027**, with smaller pilot events before that.

**Why this project exists:** the client's previous EMS failed on event day because it ran entirely on the cloud and **attendees could not connect to the internet** inside the venue (75,000 phones overload the cell towers). So the #1 design rule is:

> **Event-day check-in must work with zero internet.** Online is only for registration before the event and for syncing/reporting after.

I'm a developer using PHP/Laravel, React and MySQL, and I'm **new to deployment**. Explain deployment and infrastructure steps clearly when you get to them.

---

## Tech stack (use exactly this)

| Layer | Choice |
|---|---|
| Backend | Laravel 12, PHP 8.3 |
| Admin + public web | React + TypeScript via **Inertia.js** |
| Scanner app | Separate **React + TypeScript PWA** (Vite, `vite-plugin-pwa`), offline storage with **Dexie.js** (IndexedDB) |
| UI | Tailwind CSS + shadcn/ui |
| Database | MySQL 8 |
| Cache / queues | Redis + Laravel Horizon |
| Real-time | Laravel Reverb (WebSockets) |
| Auth / roles | Laravel Sanctum + spatie/laravel-permission |
| QR security | **Ed25519** signatures (PHP `sodium`, JS `@noble/ed25519`). Server signs with the private key; scanners verify with the public key only |
| Primary keys | **ULIDs** on all syncable tables (no auto-increment), to avoid conflicts between cloud and on-site servers |
| SMS | Semaphore (Philippine SMS provider) behind an interface so it can be swapped |
| Email | Laravel Mail (SES / Mailgun driver via config) |
| Payments (later phase) | PayMongo (GCash, Maya, cards) |
| Printing | ESC/POS thermal printers for walk-in tickets/badges |
| Monitoring | Laravel Pulse, Sentry |
| Testing | Pest (PHP), Vitest (React) |

## Repository layout (monorepo)

```
kojc-ems/
├── app/            # Laravel 12 + Inertia + React (admin, public registration, API, kiosk)
├── scanner/        # React PWA for gate scanning (offline-first)
├── deploy/
│   ├── onsite/     # Docker Compose for event-day servers
│   └── cloud/      # Notes/scripts for Ubuntu VPS (Laravel Forge or Ploi)
└── docs/           # Architecture, setup and runbooks
```

---

## Architecture

Two environments run the **same Laravel app**:

1. **Cloud (Ubuntu VPS)**: public online registration, admin, SMS/email, payments. This is the master *before* and *after* the event.
2. **On-site (2 mini PCs, Docker Compose)**: main + backup with MySQL replication, on a **staff-only LAN/Wi-Fi**. This is the master *during* the event. It serves the scanner phones, walk-in kiosks and the live dashboard.

**Event-day data flow:**
1. Registration in the cloud closes (configurable cutoff).
2. Cloud → on-site: push all registrants/credentials (export/import bundle **and** an API sync option).
3. On-site → scanner phones: each phone downloads the full credential list into IndexedDB.
4. During the event, phones validate QR codes **locally** (signature + local list) and queue check-ins. They sync to the on-site server whenever the LAN is available. Scanning must continue if Wi-Fi drops.
5. After the event: on-site → cloud sync of all check-ins and walk-ins.

**Conflict rules:**
- Check-ins are append-only events (`checkin_events`). Never update or delete them.
- Duplicate scans are flagged, not blocked silently. Follow the gate/zone re-entry rules.
- Every synced record carries `ulid`, `origin` (cloud/onsite/device id), `created_at` and `synced_at`.

**Throughput target:** about 417 check-ins per minute across about 50 gate lanes. A single scan must validate in **under 300 ms on-device** with no network.

---

## Modules

### MVP: build these first (needed for the first pilot event)

1. **Core & Admin**: users, roles/permissions (Super Admin, Event Admin, Registration Staff, Gate Supervisor, Gate Scanner, Vendor, Volunteer), audit log, system settings.
2. **Event Setup**: events, sessions/schedule, venue → zones → gates → sections, capacity limits.
3. **Registration**: public registration forms with **custom fields per event**, **group/delegation registration** (one leader registers many attendees), CSV bulk import with validation report, approval workflow, waitlist.
4. **Credentials**: Ed25519-signed QR payloads (attendee ULID, event ID, ticket type, zone access, expiry), delivery by SMS and email (queued), printable tickets/wristbands/IDs (PDF), resend by phone/email.
5. **Check-in & Access Control (scanner PWA)**: device login with gate assignment, full offline validation, gate/zone rules, re-entry rules, manual lookup by name/phone, duplicate-scan alerts, clear big-screen OK / DENIED feedback with sound and vibration, sync status indicator.
6. **Walk-in Kiosk**: fast on-site registration (minimal fields), prints a QR ticket on a thermal printer, works against the on-site server.
7. **On-site Sync & Device Management**: export/import bundles, cloud↔on-site sync API, device registry (last seen, last sync, battery, app version, pending queue count), remote "force re-sync".
8. **Live Dashboard (basic)**: real-time entries per gate (Reverb), total headcount vs capacity, scans per minute.

### Later phases (design the schema so these fit, but don't build yet)

9. Ticketing & Payments (PayMongo, receipts, refunds)
10. Seating (section/seat allocation)
11. Staff & Volunteers (shifts, gate assignments)
12. Vendor Management (registry, documents, deliverables, booth/area, load-in schedule, vendor passes)
13. Communications (SMS/email templates and blasts)
14. Incident Log (on-site issues, lost & found)
15. Attendee Portal (view ticket, update details, resend QR)
16. Full Reports & Analytics (post-event reports, Excel/PDF export)

---

## Non-functional requirements

- **Philippine Data Privacy Act (RA 10173):** consent checkbox and privacy notice on registration, minimum data collected, encrypt sensitive fields at rest, role-based access to personal data, audit every export.
- **Security:** private signing key only on the cloud server (never on-site devices or phones), rate limiting on public endpoints, CSRF/XSS protections, signed device tokens for scanners.
- **Performance:** seed and load-test with **100,000 fake attendees**. Scanner initial download of 100k records must finish in under 2 minutes on LAN.
- **Resilience:** on-site main/backup failover documented. Scanners can be pointed at the backup server from a settings screen.
- **Timezone:** Asia/Manila. Phone numbers in PH format (`09XXXXXXXXX` / `+639XXXXXXXXX`), normalized on save.

---

## How I want you to work

1. **Plan first.** Before writing code, give me:
   - the database schema (tables, key columns, relationships) for the MVP modules, designed with the later modules in mind
   - the folder structure
   - a step-by-step build order broken into small milestones

   **Then stop and wait for my approval.**
2. Build **one milestone at a time**. After each milestone: run the tests, summarize what was built, and tell me how to run/check it locally.
3. Write **Pest tests** for business rules (registration, QR signing/verification, check-in rules, sync conflict handling) and **Vitest tests** for scanner offline validation.
4. Use migrations, factories and seeders for everything. Include a `DemoSeeder` with one event, zones, gates and 100k attendees.
5. Keep code clean and conventional: Form Requests for validation, Actions/Services for business logic, Policies for authorization, no fat controllers.
6. When we reach deployment, produce:
   - `deploy/onsite/docker-compose.yml` (nginx, php-fpm, mysql main + replica, redis, reverb, horizon) with a step-by-step README for a beginner
   - `deploy/cloud/README.md`: setting up an Ubuntu VPS with Laravel Forge or Ploi, SSL, queues, scheduler, backups
   - a GitHub Actions workflow that runs tests on every push
   - `docs/event-day-runbook.md`: checklist for setup, sync, failover and post-event sync
7. If something in this spec is unclear or a better approach exists, **ask or suggest before building it**.

**Start now with step 1 (the plan). Do not write application code yet.**
