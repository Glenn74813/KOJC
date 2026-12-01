# KOJC EMS — Feature Addendum
## Barcode Scanning, Phone Enrollment, Configurable Gates, Seat Groups, and Device Management

**How to use:** Add this document to the existing `KOJC_EMS_CLAUDE_CODE_PROMPT.md` as an addendum, or paste its sections into the corresponding parts of the original specification. It extends the existing architecture; it does not replace the Laravel 12, React/TypeScript, MySQL 8, Redis, Reverb, Sanctum, Ed25519, ULID, and offline-first requirements.

## 1. Non-negotiable event-day requirement

All ticket scanning and admission decisions must continue to work with **zero internet access**. Cloud connectivity is for pre-event registration and post-event synchronization. During the event, the on-site servers and staff-only LAN are the preferred coordination layer, but each scanner must continue to validate locally if Wi-Fi/LAN connectivity is lost.

The system must support the 75,000-seat arena and the target throughput of approximately 417 check-ins per minute across approximately 50 gate lanes. Preserve the existing target of under 300 ms for local scan validation.

## 2. Barcode and scanner input support

The scanner application must support these input methods:

### 2.1 Phone camera scanning
- The React PWA uses the phone's camera to scan tickets.
- Support QR codes as the primary credential format.
- Also support selected 1D/2D barcode formats where practical, including Code 128. Keep the supported format list explicit and test each supported format on target Android and iOS browsers.
- Scan printed tickets, wristbands, and ticket codes displayed on attendee phones.
- Provide large, unmistakable VALID, WRONG GATE, DUPLICATE, and DENIED results, with configurable sound and vibration.
- Camera permission errors, unsupported browsers, low light, and camera failures must have clear operator guidance.
- Camera scanning must work offline after the PWA and event data have been downloaded.

### 2.2 External USB/Bluetooth barcode readers
- Support common USB and Bluetooth HID/keyboard-wedge barcode readers as plug-and-play input devices.
- Do not require a separate barcode-reader registration, enrollment secret, or device-management record.
- The scanner UI must accept the reader's keystroke input, detect the configured terminator (for example Enter), and submit the scanned value to the same validation pipeline used by camera scanning.
- Provide a scanner test field and setup instructions for HID mode.
- Do not claim universal compatibility: non-HID readers or readers requiring vendor-specific SDKs may need a separate integration and must be identified during hardware testing.
- A physical reader is an input peripheral. The connected phone/tablet/computer and scanner application remain responsible for authentication, ticket validation, gate enforcement, and audit logging.

### 2.3 One credential, one validation pipeline
All supported barcode formats must resolve to the same ticket/credential record and pass through the same security, event, ticket-status, seat-group, gate, duplicate, and re-entry rules. Do not create separate admission rules for camera and physical readers.

The QR credential remains the primary secure format and must retain the existing Ed25519 signature design. Do not place attendee personal information or the Ed25519 private signing key in a barcode.

## 3. Phone scanner enrollment and secret-key security

Phones and tablets running the scanner PWA must be explicitly enrolled before they can scan. A staff login alone must not silently authorize an unknown phone.

### 3.1 Enrollment flow
1. An authorized Admin or Gate Supervisor creates an enrollment invitation in Device Management.
2. The server generates a unique, high-entropy, single-use enrollment secret or short-lived pairing code for that invitation.
3. The authorized staff member opens the scanner PWA and enters/scans the pairing code.
4. The server validates the invitation, expiration, intended event, and staff/device authorization.
5. The server binds the phone to a device record and issues a device-specific signed credential/token.
6. The phone downloads its permitted event data, gate configuration, ticket verification public key, and current revocation/configuration bundle.
7. The phone displays its registered device name, assigned event, assigned gate, and synchronization status.

### 3.2 Security requirements
- Never use one permanent shared secret for all scanner phones.
- Store only a secure hash of each enrollment secret on the server; never store or log the plaintext secret.
- Enrollment secrets must be single-use, time-limited, revocable, and rate-limited.
- Issue device-specific credentials with an explicit scope, event, gate, device ID, issue time, and expiry.
- Store credentials using the strongest secure storage available to the target platform/browser. Do not claim that ordinary browser storage is equivalent to hardware-backed secure storage.
- Support device revocation, lost-device handling, credential rotation, and re-enrollment.
- Keep the Ed25519 ticket-signing private key on the cloud server only. Scanner devices receive only the public verification key.
- Audit enrollment, failed enrollment, credential rotation, device reassignment, and revocation.
- A disconnected device cannot receive an immediate remote revocation. Design a documented revocation/configuration bundle and device-authorization lease policy, and explain the residual risk until the device reconnects or its lease expires.
- Do not confuse the phone's device-authentication credential with the ticket-signing key. They serve different purposes.

## 4. Configurable gates and seat groups

Gate numbers, gate names, seat groups, capacities, and gate access rules must be configurable from the Admin Dashboard. Do not hard-code Gate 1, Gate 2, VIP, Upper Box, or any seat-group names in application logic.

### 4.1 Gate configuration
Admins with the appropriate permission can:
- Create, edit, deactivate, and reorder gates.
- Configure a gate number/code, display name, location/description, event, status, and gate type.
- Assign one or more seat groups to a gate.
- Configure whether a gate is an external admission gate, exit gate, internal/re-entry checkpoint, or another supported checkpoint type.
- Temporarily reassign gate access for operational changes or emergencies, with effective time, reason, authorizing user, and audit history.
- View the devices and staff assigned to each gate.

Gate identifiers must be stable ULIDs. The human-readable gate number or label is editable and must not be used as the database primary key.

### 4.2 Seat-group configuration and capacity
Admins can create configurable seat groups/sections and set their capacities. Example only:

| Seat group | Capacity | Primary entry gate |
|---|---:|---|
| Upper Box | 300 | Gate 1 |
| VIP | 500 | Gate 2 |
| General Admission A | 20,000 | Gate 3 |
| General Admission B | 20,000 | Gate 4 |

These figures are examples, not the final arena seating plan. The sum of configured capacities must be validated against the event's approved venue capacity, with an explicit warning or authorized override if it does not reconcile.

For each seat group, show at least:
- Total configured capacity.
- Reserved/allocated capacity.
- Issued/active ticket count.
- Checked-in count.
- Remaining capacity.
- Cancelled/refunded/voided ticket count, reported separately.

Prevent active ticket allocation beyond a seat group's capacity, using transaction-safe database logic. Do not rely only on a UI counter or cached value.

### 4.3 Gate access rules
- Each ticket/credential must carry or resolve to its assigned seat group and designated/primary entry gate.
- A seat group may have one primary gate and, if the event configuration requires it, additional explicitly authorized gates.
- The Admin Dashboard must make the mapping visible and easy to change.
- A gate must not infer access from a ticket label or barcode format. It must use the locally downloaded, signed event configuration and ticket data.

### 4.4 Wrong-gate behavior
Example: a ticket assigned to VIP / Gate 1 is scanned at Gate 2.

The scanner must:
1. Verify the ticket signature and event.
2. Verify ticket status and expiry.
3. Resolve the ticket's seat group and permitted gate(s).
4. Compare the scanning device's assigned gate with the ticket's permitted gate(s).
5. Display a clear **VALID TICKET — WRONG GATE** result if the ticket is genuine but the gate is not authorized.
6. Show the correct gate name/number and a staff instruction such as: "Please direct the attendee to Gate 1."
7. Record the attempt as a gate-mismatch scan event, including ticket/credential ID, assigned gate, actual scanned gate, seat group, device ID, staff/user ID when available, original device timestamp, and sync metadata.
8. Do not silently count the attempt as an admitted attendee or consume the ticket's one-time admission.
9. Allow an authorized supervisor to override the gate restriction only with a reason. Record the override, authorizer, actual gate, and final admission outcome in the immutable audit trail.

The UI must distinguish:
- **VALID — CORRECT GATE:** admission accepted.
- **VALID TICKET — WRONG GATE:** ticket is genuine, but direct the attendee to the assigned/authorized gate; do not count as admitted.
- **DUPLICATE / ALREADY ENTERED:** apply the configured duplicate and re-entry rules.
- **DENIED:** invalid signature, wrong event, revoked/refunded/voided/expired ticket, or another access denial.
- **SUPERVISOR OVERRIDE:** a recorded authorized exception.

Do not label a wrong-gate scan simply "invalid"; staff need to know the ticket itself may be genuine.

### 4.5 Seating scope clarification
For the initial implementation, seat groups can represent capacity-controlled sections such as Upper Box and VIP without requiring a specific row/seat map. Keep the schema extensible for a later phase with individually numbered seats, rows, seat maps, accessible seating, and assigned-seat transfers. Do not imply that a seat-group allocation is an individually assigned seat.

## 5. Phone and device management

Add a Device Management module to the Admin Dashboard.

### 5.1 Managed devices
The system must manage phones/tablets running the scanner PWA. Admins with permission can:
- View registered devices and their unique device IDs.
- Approve, activate, deactivate, revoke, and re-enroll a device.
- Assign a device to an event and gate.
- Assign the responsible staff member or operator.
- View last seen, last successful sync, battery level when available, app version, browser/platform information when available, local queue count, and current configuration version.
- Identify devices with stale event data, pending uploads, low battery, or failed synchronization.
- Trigger a force-sync request that takes effect when the device next connects.
- View device enrollment and revocation history.

Battery level and hardware/platform details are best-effort browser capabilities; show "unavailable" rather than inventing values when the browser does not expose them.

### 5.2 Plug-and-play peripherals
USB/Bluetooth HID barcode readers are not enrolled as independent scanner devices. They inherit the permissions and gate assignment of the phone/tablet/computer running the scanner application. Do not add barcode-reader registration screens to the MVP.

## 6. Offline behavior, synchronization, and duplicate risk

Preserve the original offline-first architecture and append-only `checkin_events` design.

- Every scan attempt, including wrong-gate and denied attempts where appropriate, must be recorded with an immutable event record or a clearly defined immutable scan-attempt record.
- Include ULID, event ID, ticket/credential ID when resolved, result code, seat group ID, assigned gate ID, actual gate ID, scanner device ID, origin, device timestamp, server receipt timestamp, and sync metadata.
- Preserve original device timestamps when syncing. Also record server receipt time; never overwrite the original scan time.
- Use idempotent upload identifiers so retrying a queued scan cannot create duplicate database records.
- Reconcile duplicate admissions across devices after synchronization and surface them to the supervisor dashboard.
- Do not promise that independent disconnected devices can always prevent the same ticket being accepted twice. Without shared state or connectivity, two devices may each hold a valid but stale copy of a ticket. Document this limitation and provide operational mitigations: gate-specific assignments, local on-site LAN where possible, frequent pre-entry synchronization, controlled offline windows, and supervisor exception handling.
- Define how ticket cancellations, refunds, transfers, gate changes, and device revocations are distributed to offline devices after the initial download.
- A scan accepted locally must remain in the device's durable queue until the on-site server acknowledges it. Do not delete queued events merely because a request was attempted.
- Show unsynced scan counts and last successful sync time prominently.

## 7. Admin dashboards and reports

Add the following views:
- Gate configuration and gate-to-seat-group mapping.
- Seat-group capacity dashboard: capacity, allocated/issued, checked-in, remaining.
- Live entries by gate and seat group.
- Wrong-gate attempts by gate, seat group, and time.
- Duplicate scans and supervisor overrides.
- Registered phones by event/gate, including status and last sync.
- Devices with pending scan queues, stale data, low battery, or revoked status.
- Offline scan reconciliation report.
- Exportable audit report for device enrollment, gate configuration changes, overrides, and admission exceptions.

All access to personal information and all exports must follow the existing Philippine Data Privacy Act (RA 10173) requirements and role-based access controls.

## 8. Database design additions for the planning phase

During the schema-planning milestone, assess and include at least these entities. Use ULIDs on all syncable tables and follow the existing timestamp/origin/sync conventions where applicable.

| Table / entity | Purpose and important fields |
|---|---|
| `event_gates` | Event-specific gates: `id`, `event_id`, `gate_code`, `name`, `location_description`, `gate_type`, `status` |
| `seat_groups` | Capacity-controlled sections: `id`, `event_id`, `name`, `capacity`, `status` |
| `seat_group_gate_access` | Many-to-many authorized gate mapping: `id`, `seat_group_id`, `gate_id`, `is_primary`, `effective_from`, `effective_until` |
| `scanner_devices` | Registered phone/tablet: `id`, `device_uuid`, `name`, `platform`, `app_version`, `status`, `last_seen_at`, `last_sync_at` |
| `scanner_device_assignments` | Event/gate/staff assignment history: `id`, `device_id`, `event_id`, `gate_id`, `staff_user_id`, `effective_from`, `effective_until`, `status` |
| `device_enrollment_tokens` | Single-use enrollment invitation: `id`, `token_hash`, `expires_at`, `used_at`, `revoked_at`, `created_by` |
| `device_credentials` | Device-specific credential metadata/hash, scope, issue/expiry/revocation timestamps; never store plaintext enrollment secrets |
| `ticket` / credential allocation fields | Add or plan `seat_group_id` and `assigned_gate_id` (or equivalent normalized allocation relation) |
| `checkin_events` / scan attempts | Add `result_code`, `seat_group_id`, `assigned_gate_id`, `scanned_gate_id`, `device_id`, `override_by`, `override_reason`, `device_scanned_at`, and server receipt/sync fields |

The final normalized schema is a planning deliverable, not a command to create duplicate tables if equivalent entities already exist. Review the existing model before proposing migrations. Add unique constraints and indexes for event/gate codes, device UUIDs, ticket allocation, and idempotent scan upload. Use foreign keys and transaction-safe capacity enforcement.

## 9. Additional build milestones

Add these to the original milestone plan, preserving the instruction to present the full plan first and wait for approval before writing application code.

1. **Gate and seat-group configuration:** migrations, relationships, admin CRUD, capacity rules, primary and alternate gate mapping.
2. **Phone enrollment and device security:** one-time enrollment, device-specific credentials, assignment, revocation, audit log.
3. **Unified barcode input:** camera QR/barcode scanning and USB/Bluetooth HID keyboard-wedge input using one validation pipeline.
4. **Gate-aware ticket validation:** correct-gate, wrong-gate, duplicate, denied, and supervisor-override outcomes.
5. **Offline synchronization and reconciliation:** durable local queue, idempotent upload, stale configuration handling, cross-device duplicate reconciliation.
6. **Operations dashboards and reports:** gate/seat-group occupancy, device health, wrong-gate events, overrides, offline queue status.

Reorder or combine milestones if dependencies justify it, but explain the reason. Keep each milestone small, testable, and subject to user approval before moving to the next one.

## 10. Required tests and acceptance criteria

Add Pest and Vitest coverage for:
- Enrollment secret is single-use, expires, is rate-limited, and cannot be reused.
- A revoked or expired phone credential cannot newly enroll or synchronize as an authorized device.
- A registered phone can validate offline using only the public ticket verification key and downloaded event data.
- An unregistered phone cannot enter scanner mode.
- USB/Bluetooth HID scanner input reaches the same validation pipeline as camera input.
- Supported barcode formats decode correctly on the target devices.
- Seat-group capacity cannot be exceeded under concurrent ticket allocation.
- A ticket assigned to Gate 1 scanned at Gate 1 is accepted.
- A ticket assigned to Gate 1 scanned at Gate 2 returns WRONG GATE, is recorded, and is not counted as admitted.
- An authorized supervisor override records the user and mandatory reason.
- A seat group with multiple authorized gates accepts tickets at those gates.
- Inactive gates and expired gate assignments are rejected.
- Repeated sync uploads are idempotent.
- Offline scan timestamps and device IDs survive synchronization.
- Conflicting offline admissions are detected and shown for review.
- Device revocation and configuration changes are applied after a disconnected device reconnects.
- Existing performance targets remain met, including under-300-ms local validation and the 100,000-attendee download target.

Before the main event, conduct a realistic multi-gate rehearsal with disconnected phones, simultaneous scans, duplicate tickets, wrong-gate tickets, revoked tickets, device loss, on-site server failover, and post-event synchronization.

## 11. Product comparison and design references

Use these systems as product/architecture references, not as instructions to copy their proprietary implementation:

### Ticketmaster Presence / TM1 Entry
Ticketmaster's Presence API documents scanner configuration, ticket validation, entry/exit scanning, and offline scan upload. Its documented workflow configures devices before scanning and uploads offline scans with their original timestamp and device ID after connectivity returns. It also models external and internal gate behavior. This is the closest reference for KOJC's gate operations and scanner lifecycle.

Reference: https://developer.ticketmaster.com/products-and-docs/apis/presence/

### Eventbrite Organizer
Eventbrite documents mobile QR ticket scanning, attendee lookup, multi-device check-in synchronization, live attendance tracking, and on-site sales. It is a useful reference for organizer usability and attendee check-in workflows. Its public feature page does not establish the same venue-owned, on-site-server-first architecture and configurable seat-group-to-gate enforcement required by KOJC.

Reference: https://www.eventbrite.com/features/check-in-app/

### HelixPay (Philippines)
HelixPay markets ticket creation and sales, custom QR codes, on-site ticket scanning, access roles such as Event Manager and Ticket Scanner, and Philippine payment methods. It is a relevant local-market reference for ticket sales and event operations. Its public product page does not provide enough technical detail to confirm the specific offline, device-enrollment, or gate/seat-group controls required by KOJC.

Reference: https://helixpay.ph/

### KOJC's intended differentiation
KOJC is not merely a ticket-selling website or a generic check-in app. It is a venue-specific, offline-first event admission and operations platform designed around:
- Cloud registration before the event and cloud reporting after the event.
- On-site servers as the event-day system of record.
- Local ticket verification on scanner devices.
- Configurable gates, capacity-controlled seat groups, and wrong-gate redirection.
- Secure enrollment and lifecycle management of phone scanners.
- Plug-and-play HID barcode peripherals.
- Multi-device offline scan queues and post-event conflict reconciliation.
- 75,000-attendee operations and documented failover procedures.

Do not claim KOJC is superior to a commercial product without measured tests. Validate the differentiators in pilots and load tests.

## 12. Additional planning questions to resolve before implementation

During the planning phase, identify these decisions and ask for approval where necessary:
1. Can a seat group have multiple authorized entry gates, or must every ticket have exactly one assigned gate?
2. Is the example capacity allocation illustrative only, or will the client provide an approved 75,000-seat capacity map?
3. Does the event require exit scanning and re-entry, or is admission one-way?
4. Which exact phone models, operating systems, browsers, and barcode-reader models will be used in the pilot?
5. Should wrong-gate attempts always be redirected, or may certain roles/gates permit supervisor override?
6. What maximum offline authorization lease duration is acceptable for a phone that cannot reconnect?
7. Is individual assigned seating required for the first pilot, or are capacity-controlled seat groups sufficient?

**Working instruction:** Update the original database schema, folder structure, and milestone plan to include these requirements. Continue to follow the original instruction: plan first, show the schema and build sequence, then stop and wait for approval. Do not write application code until approval is explicitly given.
