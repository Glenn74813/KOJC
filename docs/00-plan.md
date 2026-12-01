# KOJC EMS — Implementation Plan (for approval)

Status: **Approved and implemented (M0–M14).** Open questions in §5 were resolved with the proposed defaults; see docs/architecture.md for deviations.
Sources: `KOJC_EMS_CLAUDE_CODE_PROMPT.md` + `KOJC_EMS_FEATURE_ADDENDUM.md`.

---

## 0. Guiding decisions (summary)

| # | Decision | Why |
|---|---|---|
| D1 | The scanner decides admission **locally** from (a) the Ed25519-verified QR, (b) the downloaded ticket list, and (c) the downloaded **signed event config** (gates, seat groups, gate access). The server never has to answer in real time. | Zero-internet requirement; under 300 ms validation. |
| D2 | The QR carries **identifiers, not permissions**: ticket ULID, event, ticket type, seat group, credential version, expiry, key id + signature. Gate permissions come from the config bundle. | Gate changes on event day don't require reissuing 75k tickets (Addendum §4.3). |
| D3 | **Two signing keys with different jobs.** The *ticket key* (Ed25519) lives on the cloud only and signs tickets. A separate *on-site bundle key* signs config/revocation bundles on event day. It cannot mint tickets. | The on-site server must be able to push gate changes/revocations while offline without holding the ticket private key. |
| D4 | **Every scan attempt** (valid, wrong gate, duplicate, denied, override) is one immutable row in `checkin_events`. Its ULID is generated **on the phone** and doubles as the idempotency key (`INSERT … ON DUPLICATE KEY` no-op). | Append-only, idempotent retries, original timestamps preserved. |
| D5 | "Who is inside" is a **derived projection** (`ticket_admissions`), rebuildable from `checkin_events`. Conflicts (two devices admitted the same ticket offline) are detected during ingest and written to `admission_conflicts`. | Admissions are never updated in place. Duplicates are surfaced, not hidden. |
| D6 | Seat-group capacity is enforced with an **atomic conditional update** (`UPDATE seat_groups SET allocated_count = allocated_count + 1 WHERE id = ? AND allocated_count < capacity`) inside the allocation transaction. A scheduled job reconciles the counter with a real `COUNT(*)`. | Transaction-safe under concurrency without table locks (Addendum §4.2). |
| D7 | Personal data (phone, email, sensitive custom fields) is **encrypted at rest** (Laravel encrypted casts). A **blind index** (HMAC-SHA256) on normalized phone/email allows lookup and dedupe. | RA 10173 plus fast search. |
| D8 | Scanner phones receive the **minimum PII**: display name, masked phone (`0917***4567`), and a salted phone hash for manual lookup. No email, no custom fields. | Privacy if a phone is lost. Flagged as Q9. |
| D9 | Camera scanning uses the `barcode-detector` ponyfill (zxing-cpp WebAssembly, precached for offline use). It uses the native `BarcodeDetector` where present and WASM elsewhere, including iOS Safari. Supported formats: **QR (primary) and Code 128**. | One explicit, testable format list (Addendum §2.1). |
| D10 | **Code 128 carries only the ticket's short code** (10 chars, Crockford base32). It is too short to hold a signature, so it is accepted only if the short code exists in the downloaded list. It then goes through the exact same rules pipeline. | Honest security trade-off. Flagged as Q8. |
| D11 | Device authentication = a bearer device credential **plus a non-extractable WebCrypto P-256 key** created at enrollment. Sync requests are signed with it, so a copied token alone is useless. Not hardware-backed, and the docs will say so. | "Strongest available storage" without overclaiming (Addendum §3.2). |
| D12 | Devices hold an **authorization lease** (e.g. 12 h, configurable) inside their signed config bundle. Once it expires, the scanner refuses to scan until it reconnects. | Bounds the residual risk of a lost, offline phone (Addendum §3.2). |
| D13 | Local development runs on **Docker** (PHP 8.3 + MySQL 8 + Redis containers). Composer, MySQL and Redis aren't installed on this machine, and the host PHP is 8.5. | Matches production (PHP 8.3) and doubles as deployment practice. |

---

## 1. Database schema (MVP, designed for later phases)

### Conventions
- **ULID primary keys** (`char(26)`, Laravel `HasUlids`) on every syncable table. Pure lookup/pivot tables from packages keep their defaults.
- Syncable tables also carry: `origin` (`cloud` | `onsite-main` | `onsite-backup` | `device:<ulid>`), `created_at`, `updated_at`, `synced_at` (nullable).
- Mutable syncable tables carry a `row_version` (unsigned int, incremented on update). Sync uses last-writer-wins by `(updated_at, row_version)`, with an **ownership rule**: cloud owns registration data before cutoff, on-site owns it during the event window.
- Append-only tables (`checkin_events`, `audit_logs`, `ticket_status_changes`, `device_status_history`) have no `updated_at` and no update or delete code paths.
- Money (later phase) is stored as integer centavos.
- All datetimes are stored in UTC and displayed in `Asia/Manila`.

### 1.1 Core & Admin
| Table | Key columns | Notes |
|---|---|---|
| `users` | id, name, email (unique), phone, password, status (`active`/`disabled`), last_login_at, origin, sync cols | Staff only. Attendees are **not** users. |
| `roles`, `permissions`, `model_has_roles`, `model_has_permissions`, `role_has_permissions` | spatie defaults, morph key configured for ULIDs | Roles: Super Admin, Event Admin, Registration Staff, Gate Supervisor, Gate Scanner, Vendor, Volunteer. |
| `event_user` | event_id, user_id, role_scope | Limits staff to specific events. |
| `audit_logs` | id, user_id?, device_id?, action, subject_type/subject_id, event_id?, old_values json, new_values json, reason, ip, user_agent, origin, created_at | Append-only. Covers PII exports, enrollments, overrides and gate changes. |
| `settings` | id, event_id? , key, value json, updated_by | Global settings or per-event overrides. |

### 1.2 Event setup, gates and seat groups
| Table | Key columns | Notes |
|---|---|---|
| `venues` | id, name, address, approved_capacity | KOJC arena = 75,000. |
| `venue_zones` | id, venue_id, code, name, description | Physical areas (Lower Bowl, Upper Bowl …). Reusable across events. |
| `events` | id, venue_id, name, slug, starts_at, ends_at, status (`draft`/`registration_open`/`registration_closed`/`live`/`closed`/`archived`), approved_capacity, registration_opens_at, registration_closes_at, **reentry_policy** (`none`/`exit_scan_required`/`unlimited`), duplicate_window_seconds, device_lease_hours, config_version, origin, sync cols | `config_version` is bumped on any gate/seat-group/access change. |
| `event_sessions` | id, event_id, name, starts_at, ends_at, venue_zone_id? | Schedule. |
| `event_gates` | id, event_id, venue_zone_id?, **gate_code** (editable label, e.g. "G1"), name, location_description, **gate_type** (`entry`/`exit`/`entry_exit`/`internal_checkpoint`), status (`active`/`inactive`), sort_order | `UNIQUE(event_id, gate_code)`. The ULID is the stable identity (Addendum §4.1). |
| `seat_groups` | id, event_id, venue_zone_id, code, name, color, **capacity**, follows_zone, numbered, **allocated_count**, seat_cursor, allow_walkin, status, sort_order | **Derived from the venue's zones** (one per zone per event, `UNIQUE(event_id, venue_zone_id)`), maintained by `EventSeating`; see docs/plans/seating-simplification.md. `UNIQUE(event_id, code)`. The sum of capacities is checked against `events.approved_capacity`, with a warning or an audited override. |
| `seat_group_gate_access` | id, seat_group_id, gate_id, is_primary, effective_from, effective_until?, reason?, authorized_by?, created_by | History is kept through effective windows. A temporary reassignment is a new row with a window. "One active primary per seat group" is enforced by a generated-column unique index. |
| `ticket_types` | id, event_id, code, name, default_seat_group_id?, reentry_allowed (nullable = inherit), valid_from?, valid_until?, max_per_registration, price_centavos? *(later)* | |
| **Later:** `seats` | id, seat_group_id, row, number, accessibility flags, status | Phase 10. `tickets.seat_id` is reserved as a nullable column now. |

### 1.3 Registration
| Table | Key columns | Notes |
|---|---|---|
| `registration_forms` | id, event_id, name, status, requires_approval, waitlist_enabled, max_group_size, consent_text, consent_version, privacy_notice_url | |
| `registration_form_fields` | id, form_id, key, label, type (`text`/`select`/`date`/`checkbox`/…), options json, validation_rules json, is_required, **is_sensitive** (→ encrypted), applies_to (`leader`/`each_attendee`), sort_order | Custom fields per event. |
| `registrations` | id, event_id, form_id, **reference_code** (unique, human-friendly), type (`individual`/`group`), **channel** (`online`/`import`/`kiosk`/`admin`), status (`pending`/`approved`/`rejected`/`waitlisted`/`cancelled`), waitlist_position?, leader_attendee_id?, consent_at, consent_version, submitted_ip, approved_by?, approved_at?, import_batch_id?, origin, sync cols | One group/delegation = one registration. Later phases hang `orders`/`payments` off this. |
| `attendees` | id, event_id, registration_id, first_name, last_name, **search_name** (normalized), phone (encrypted), **phone_bidx**, email (encrypted)?, **email_bidx**?, custom_fields (encrypted json), status, origin, sync cols, row_version | Phones normalized to `+639XXXXXXXXX` on save. Blind indexes are used for lookup and dedupe. |
| `import_batches` | id, event_id, uploaded_by, original_filename, stored_path, status, total_rows, valid_rows, invalid_rows, report_path, committed_at? | CSV import with a downloadable validation report. Rows are validated before commit. |

### 1.4 Credentials / tickets
| Table | Key columns | Notes |
|---|---|---|
| `tickets` | id, event_id, attendee_id, ticket_type_id, **seat_group_id**, **assigned_gate_id?** (primary-gate snapshot for printing), venue_seat_id? + seat_label? (numbered zones; unique per event while active), **short_code** (unique), status (`active`/`cancelled`/`refunded`/`voided`/`transferred`/`revoked`), credential_version, issued_at, expires_at, revoked_at?, revoke_reason?, signing_key_id, origin, sync cols, row_version | Admission rules resolve gates from `seat_group_gate_access`, not from the snapshot. |
| `ticket_status_changes` | seq (auto-inc, server-local), ticket_id, from_status, to_status, credential_version, changed_by, reason, changed_at | Append-only **delta feed**. Scanners pull "changes since seq N" for revocations, cancellations and transfers. |
| `signing_keys` | id, kid, purpose (`ticket`/`onsite_bundle`), algorithm (`ed25519`), public_key, status, activated_at, retired_at | **Public keys only.** Private keys live in env/secret files. |
| `credential_deliveries` | id, ticket_id, channel (`sms`/`email`/`print`), destination_masked, status, provider, provider_message_id, attempts, last_error, sent_at | Queued, retryable, with resend support. |
| `credential_bundles` | id, event_id, kind (`full`/`delta`), version, from_seq, to_seq, record_count, sha256, signature, path, generated_at | Pre-built gzip files that scanners download. |

**QR payload v1** (binary, base64url, ~120 chars, fits a QR code at a scannable density):
`ver(1) | kid(1) | ticket_ulid(16) | event_ulid(16) | ticket_type_idx(2) | seat_group_idx(2) | cred_version(2) | expires_epoch(4) | ed25519_sig(64)`.
Shared test vectors (`docs/qr-test-vectors.json`) are verified by both Pest and Vitest.

### 1.5 Check-in & access control
| Table | Key columns | Notes |
|---|---|---|
| `checkin_events` | **id (ULID generated on device = idempotency key)**, event_id, ticket_id?, raw_code_hash?, input_method (`camera_qr`/`camera_code128`/`hid`/`manual_lookup`), direction (`in`/`out`), **result_code** (`VALID`, `WRONG_GATE`, `DUPLICATE`, `REENTRY_OK`, `EXIT_OK`, `OVERRIDE_ADMITTED`, `DENIED_SIGNATURE`, `DENIED_WRONG_EVENT`, `DENIED_STATUS`, `DENIED_EXPIRED`, `DENIED_UNKNOWN`, `DENIED_GATE_INACTIVE`, `DENIED_LEASE_EXPIRED`), **admitted** (bool), seat_group_id?, assigned_gate_id?, **scanned_gate_id**, **device_id**, operator_user_id?, override_by?, override_reason?, overrides_checkin_id?, **device_scanned_at** (ms), **received_at**, synced_to_cloud_at?, config_version, bundle_version, origin | Append-only. Indexes: (event_id, scanned_gate_id, device_scanned_at), (ticket_id, device_scanned_at), (result_code). |
| `ticket_admissions` | ticket_id (PK), event_id, state (`inside`/`outside`), first_admitted_at, last_checkin_id, admit_count | Projection rebuilt from events (`php artisan checkins:rebuild`). |
| `admission_conflicts` | id, event_id, ticket_id, checkin_ids json, device_ids json, type (`multi_device_admission`/`admitted_after_revocation`), status (`open`/`reviewed`/`dismissed`), reviewed_by?, notes | Created by ingest, shown on the supervisor dashboard. |

### 1.6 Devices (scanners and kiosks)
| Table | Key columns | Notes |
|---|---|---|
| `scanner_devices` | id, **device_uuid** (unique, client-generated), **device_type** (`scanner`/`kiosk`), name, platform, user_agent, app_version, status (`pending`/`active`/`suspended`/`revoked`/`lost`), public_key (WebCrypto P-256), enrolled_at, last_seen_at, last_sync_at, battery_level?, battery_charging?, pending_queue_count, config_version, bundle_version, ticket_delta_seq, force_sync_requested_at?, origin, sync cols | Battery and platform are nullable and shown as "unavailable" when the browser doesn't expose them. |
| `scanner_device_assignments` | id, device_id, event_id, gate_id?, staff_user_id?, effective_from, effective_until?, status, assigned_by | Full assignment history. |
| `device_enrollment_tokens` | id, event_id, gate_id?, intended_staff_user_id?, **token_hash** (SHA-256), code_hint (last 2 chars), expires_at, used_at?, used_by_device_id?, revoked_at?, failed_attempts, created_by | Single-use, short-lived, and rate-limited. The plaintext secret is shown once and never logged. |
| `device_credentials` | id, device_id, **token_hash**, scopes json, event_id, gate_id?, issued_at, **lease_expires_at**, last_used_at, revoked_at?, rotated_from_id? | Rotation and revocation history. |
| `device_status_history` | id, device_id, from_status, to_status, actor_id, reason, created_at | Append-only. |
| `kiosk_printers` *(in settings json for MVP)* | — | ESC/POS host/port per kiosk. |

### 1.7 Sync
| Table | Key columns | Notes |
|---|---|---|
| `sync_runs` | id, direction (`cloud_to_onsite`/`onsite_to_cloud`), mode (`bundle_file`/`api`), status, started_at, finished_at, counts json, checksum, error, initiated_by | |
| `sync_cursors` | id, peer, table_name, cursor_updated_at, cursor_id | Per-table incremental cursors. |

### 1.8 Later-phase placeholders (not built, but the schema leaves room)
`orders`/`payments`/`refunds` → link to `registrations` · `seats` → `tickets.seat_id` · `staff_shifts` → `users`, `event_gates` · `vendors`, `vendor_documents`, `vendor_passes` (a vendor pass = a ticket with a vendor ticket type) · `message_templates`, `message_blasts` → reuse `credential_deliveries`-style delivery rows · `incidents`, `lost_found_items` · attendee portal → magic-link via `registrations.reference_code` + phone OTP.

### Relationship sketch
```
venues ─< venue_zones
venues ─< events ─< event_sessions
events ─< event_gates >─< seat_groups   (via seat_group_gate_access, time-windowed)
events ─< ticket_types, registration_forms ─< registration_form_fields
events ─< registrations ─< attendees ─< tickets >─ seat_groups / ticket_types
tickets ─< ticket_status_changes ; tickets ─< checkin_events >─ scanner_devices, event_gates
tickets ─ ticket_admissions ; admission_conflicts
scanner_devices ─< scanner_device_assignments, device_credentials, device_status_history
```

---

## 2. Folder structure

```
KOJC Event Management System/      (repo root = "kojc-ems")
├── app/                           Laravel 12 + Inertia + React/TS
│   ├── app/
│   │   ├── Actions/               single-purpose business actions (RegisterAttendee, AllocateTicket, IngestCheckins …)
│   │   ├── Domain/Checkin/        AdmissionRules, ResultCode enum (PHP mirror of the scanner rules)
│   │   ├── Enums/
│   │   ├── Http/{Controllers,Requests,Middleware,Resources}/
│   │   │   ├── Controllers/Admin/   Inertia admin pages
│   │   │   ├── Controllers/Public/  public registration
│   │   │   └── Controllers/Api/Device/  scanner/kiosk API (enroll, bundles, checkins, heartbeat)
│   │   ├── Models/  Policies/  Jobs/  Events/ (Reverb broadcasts)
│   │   └── Services/
│   │       ├── Credentials/       Ed25519 signer, QR codec, PDF tickets
│   │       ├── Devices/           enrollment, credentials, lease
│   │       ├── Sync/              bundle export/import, API sync
│   │       ├── Messaging/         SmsGateway interface + SemaphoreSmsGateway, LogSmsGateway
│   │       └── Printing/          EscPosTicketPrinter
│   ├── database/{migrations,factories,seeders}/   incl. DemoSeeder (100k attendees)
│   ├── resources/js/{pages,components,layouts,lib}/   shadcn/ui
│   ├── routes/{web.php,api.php,channels.php,console.php}
│   └── tests/{Feature,Unit}/      Pest
├── scanner/                       React + TS PWA (Vite, vite-plugin-pwa, Dexie)
│   └── src/
│       ├── core/                  PURE logic, no DOM: qr-codec, verify, rules (validate()), result-codes
│       ├── db/                    Dexie schema: tickets, config, queue, meta
│       ├── input/                 camera (barcode-detector), hid-wedge listener, manual lookup
│       ├── sync/                  enrollment, bundle download, delta pull, upload queue, heartbeat
│       ├── ui/                    screens: Enroll, Scan, Result, Lookup, Status, Settings, HidTest
│       └── __tests__/             Vitest (incl. shared QR test vectors, 100k-record perf test)
├── deploy/
│   ├── dev/                       docker-compose for local development
│   ├── onsite/                    docker-compose (nginx, php-fpm, mysql main+replica, redis, reverb, horizon) + README
│   └── cloud/                     Ubuntu VPS guide (Forge/Ploi), backups
├── docs/                          this plan, architecture, offline-risk notes, qr-test-vectors.json, event-day-runbook.md
└── .github/workflows/tests.yml
```

---

## 3. Milestones (build order)

Each milestone ends with: tests passing, a summary, and "how to check it locally". I'll pause after each one for your approval.

| # | Milestone | Delivers | Key tests |
|---|---|---|---|
| **M0** | **Dev environment & skeleton** | `deploy/dev` Docker (PHP 8.3, MySQL 8, Redis, Mailpit). Laravel 12 + React/TS Inertia starter + Pest. Scanner Vite PWA shell + Vitest. GitHub Actions CI (moved earlier so every milestone is tested). Beginner README. | smoke tests green in CI |
| **M1** | **Core & Admin** | ULID users, roles/permissions seeder, policies, audit log service, settings, admin layout, staff management | role access, audit written on sensitive actions |
| **M2** | **Event setup, gates & seat groups** *(Addendum 1)* | venues/zones/events/sessions CRUD, gate CRUD with reorder/deactivate, seat groups + capacity reconciliation warning, gate-access mapping UI (primary/alternates, temporary reassignment with reason), `config_version` bumping | capacity sum warning; one active primary per group; reassignment audited |
| **M3** | **Registration** | form builder with custom fields, public registration (consent, PH phone normalization, rate limiting), group/delegation registration, approval workflow, waitlist + promotion, encryption + blind indexes, **transaction-safe ticket allocation** | concurrent allocation never exceeds capacity; phone normalization; waitlist promotion |
| **M4** | **CSV bulk import** | upload → validate → report → commit, in queued chunks | bad rows reported, good rows committed, re-import dedupe |
| **M5** | **Credentials** | Ed25519 key management (`ems:keys:generate`), QR codec + shared test vectors, short codes / Code 128, PDF tickets/wristbands, queued SMS (Semaphore behind interface) + email, resend | sign/verify vectors; tampered payload fails; delivery retries |
| **M6** | **Device enrollment & management (backend + admin)** *(Addendum 2)* | enrollment invitations (single-use, TTL, rate limit), device credentials + P-256 request signing, leases, assignment, revoke/lost/re-enroll/rotate, force-sync flag, history, audit | every enrollment test in Addendum §10 |
| **M7** | **Scanner PWA: enrollment, offline shell, data download** | enroll screen, signed config + full ticket bundle → Dexie, delta pulls, sync status, settings (switch to backup server) | 100k-record download/import timing; unregistered phone can't scan |
| **M8** | **Validation engine & input** *(Addendum 3+4)* | pure `validate()` (signature → event → status/expiry → lease → gate active → seat-group gate access → duplicate/re-entry), camera QR/Code 128, HID wedge + test field, manual lookup, result screens (VALID / WRONG GATE / DUPLICATE / DENIED / OVERRIDE), sound/vibration settings, supervisor override (PIN-verified offline) | all gate-rule cases in §10; HID and camera hit the same pipeline; validation under 300 ms on 100k records |
| **M9** | **Check-in sync & reconciliation** *(Addendum 5)* | durable upload queue (deleted only on ack), idempotent ingest, admissions projection, conflict detection, heartbeat (battery/queue/version), revocation/config deltas applied on reconnect | repeated uploads idempotent; timestamps preserved; conflicts detected; revocation applied after reconnect |
| **M10** | **Walk-in kiosk** | minimal-field kiosk UI (enrolled as `kiosk` device), on-site ticket issue, ESC/POS printing. On-site issued tickets are signed how? → see Q10 | walk-in flow, capacity respected |
| **M11** | **Cloud ↔ on-site sync** | export/import bundle (`ems:sync:export/import`, signed + checksummed) and API sync, ownership/cutoff rules, post-event upload of check-ins and walk-ins | round-trip without duplicates; ULID collisions impossible; ownership respected |
| **M12** | **Live dashboard & operations reports** *(Addendum 6)* | Reverb live entries per gate/seat group, headcount vs capacity, scans/min, seat-group capacity dashboard, wrong-gate report, duplicates/overrides, device health, reconciliation report, audited exports (CSV/XLSX) | export writes audit log; RBAC on PII |
| **M13** | **Performance & load** | `DemoSeeder` (1 event, zones, gates, seat groups, 100k attendees) — available from M3, **load-tested here**: k6 for ingest throughput (≥ 417/min with headroom ×10), scanner download benchmark on LAN | targets met, documented |
| **M14** | **Deployment & runbooks** | `deploy/onsite` compose + replica + failover README, `deploy/cloud/README.md`, `docs/event-day-runbook.md`, offline-risk & lease policy doc | dry-run on a spare machine |

Why I reordered: CI moved into M0 so every milestone is tested from day one. Device enrollment (M6) comes **before** the scanner PWA (M7–M9) because an unregistered phone must not be able to scan at all. Load testing has its own milestone, but the 100k seeder exists from M3 so performance stays visible throughout.

---

## 4. Known limitations (to be documented, not hidden)

1. **Offline double admission.** Two disconnected phones can each admit the same ticket. Mitigations: gate-specific seat groups (a ticket is only valid at 1–2 gates), on-site LAN as the normal path, sync every few seconds when connected, conflicts surfaced for supervisors.
2. **Revocation latency.** A disconnected phone learns about revocations only on reconnect, or stops scanning entirely once its lease expires.
3. **Browser storage is not hardware-secure.** The WebCrypto key is non-extractable, but a compromised or unlocked device can still use it while the lease lasts.
4. **Code 128 is unsigned.** Its security relies on the downloaded list.
5. **HID readers.** Only keyboard-wedge (HID) mode is supported. Others need hardware testing.

---

## 5. Questions to resolve before M1

**From the addendum (§12):**
1. Can a seat group have **multiple authorized gates**? *(Schema supports it; default = 1 primary + optional alternates.)*
2. Is the capacity table illustrative, or will the client provide the **approved 75,000-seat map**?
3. **Exit scanning / re-entry**, or one-way admission? *(Configurable per event; what's the pilot default?)*
4. **Pilot hardware:** phone models, OS/browsers, barcode-reader models?
5. **Wrong-gate override:** which roles/gates may override? *(Proposed: Gate Supervisor only, reason mandatory.)*
6. **Max offline lease** for a phone that can't reconnect? *(Proposed: 12 h, configurable per event.)*
7. **Individual assigned seats** in the first pilot, or are seat groups enough? *(Proposed: seat groups only.)*

**Mine:**
8. Accept **Code 128 = unsigned short code** validated against the local list (D10), or QR-only for admission?
9. Accept **minimal PII on phones** (name + masked phone + salted hash) for offline manual lookup (D8)?
10. **Walk-in tickets on event day:** the ticket private key must stay in the cloud, but walk-ins are created on-site with no internet. Options: (a) **on-site walk-in key** — a separate Ed25519 key with `purpose=walkin`, valid only for walk-in ticket types, scanners trust both keys *(recommended)*; (b) walk-ins are unsigned and list-validated like Code 128; (c) pre-generate a pool of signed blank walk-in tickets in the cloud before the event.
11. **Supervisor override offline:** a supervisor PIN verified on the phone (hash in the config bundle), or a supervisor badge QR? *(Proposed: badge QR signed by the cloud + PIN.)*
12. **Dev environment:** OK to use Docker for local development (D13) instead of installing Composer/MySQL/Redis on the host?
