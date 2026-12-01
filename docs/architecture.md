# Architecture overview

See `00-plan.md` for the schema and decisions, `device-api.md` for the scanner contract, `qr-format.md` for the
credential, `offline-risk.md` for limitations and `event-day-runbook.md` for operations.

## Components

| Component | Where | Notes |
|---|---|---|
| Laravel 12 app (`app/`) | cloud + on-site | admin (Inertia/React), public registration, device API, sync API, kiosk |
| Scanner PWA (`scanner/`) | phones | offline-first, Dexie/IndexedDB, Ed25519 verify, camera + HID input |
| MySQL 8 | cloud; on-site main + replica | ULID keys on all syncable tables |
| Redis + Horizon | both | queues (SMS/email/import), cache, sessions |
| Reverb | both | WebSocket push to the live dashboard (falls back to 10 s polling) |

## Keys

| Key | Lives on | Signs |
|---|---|---|
| ticket (Ed25519) | cloud only | QR credentials |
| walkin (Ed25519) | on-site PCs (and optionally cloud) | walk-in QR credentials only |
| bundle (Ed25519) | each server | scanner config bundles |
| device P-256 | each phone (non-extractable) | API requests |
| APP_KEY / EMS_BLIND_INDEX_KEY / EMS_SYNC_SECRET | cloud + on-site (identical) | encryption at rest / search / server-to-server sync |

## Data flow

1. Registration (cloud): public form → registration → capacity-checked ticket → signed QR → SMS (Semaphore) / email.
2. Cutoff → `ems:sync pull` (or bundle file) → on-site main → replicated to backup.
3. Phones enroll on site, download config + tickets, validate locally, queue every scan attempt.
4. Upload → idempotent ingest → admissions projection + conflict detection → live dashboard.
5. After: `ems:sync push` → cloud reports.

## Differences from the original spec (and why)

- **Sanctum is not used for devices.** Phones authenticate with device-specific credentials + request signatures,
  which Sanctum does not provide; staff use normal session auth.
- **Kiosk = staff web page** (Registration Staff role, on-site server) instead of an enrolled kiosk device; printing via
  ESC/POS over the network or PDF.
- **Supervisor override offline = supervisor PIN** (PBKDF2) instead of a badge QR + PIN.
- **Ticket-type `reentry_allowed`**: `false` = single entry, `true` = unlimited re-entry, empty = event policy.
- **Demo data** respects the 75,000 capacity: extra attendees are waitlisted unless `DEMO_LOADTEST=1`.
