# Device API & scanner contract

The scanner PWA (`scanner/`) talks to the **on-site server** (or the cloud before the event) at `<server>/api/device/v1/…`.
All responses are JSON. Errors look like `{ "code": "SOME_CODE", "message": "human text" }`.

## 1. Enrollment (no auth)

`POST /api/device/v1/enroll` (rate-limited, 10/min per IP)

```json
{ "code": "AB12-CD34-EF56", "device_uuid": "<uuid generated once and stored on the phone>",
  "name": "optional", "platform": "Android 14 / Chrome", "user_agent": "...", "app_version": "1.0.0",
  "public_key": "<base64 SPKI DER of a WebCrypto ECDSA P-256 key, created non-extractable>" }
```

- `201` → `{ "device_id", "token", "config": <ConfigBundle> }`. Store `token` (format `<device_id>.<secret>`).
- `422` → `{ "code": "ENROLLMENT_FAILED" }` (unknown, used, expired, revoked or wrong code). Codes are single-use, expire (default 30 min) and lock after 5 wrong guesses.
- A pairing code may have no event (phone enrolled ahead of time). The config bundle then has `"event": null`, heartbeat returns `event_id: null`, and ticket endpoints answer `409` until an admin assigns the device; the app shows "waiting for an event" and polls heartbeat each cycle.
- Pairing codes are 12 Crockford-base32 characters, shown as `XXXX-XXXX-XXXX`. Normalize user input: uppercase, strip spaces/dashes, `O→0`, `I→1`, `L→1`.

## 2. Authenticated requests

Every other call sends:

| Header | Value |
|---|---|
| `Authorization` | `Bearer <token>` |
| `X-Device-Timestamp` | current time in **ms** (corrected by `server_time_ms` offset) |
| `X-Device-Signature` | base64 of the raw (r‖s, 64 bytes) ECDSA P-256/SHA-256 signature over the canonical string |

Canonical string: `METHOD + "\n" + PATH_WITH_QUERY + "\n" + TIMESTAMP + "\n" + sha256_hex(BODY)`
- `PATH_WITH_QUERY` is e.g. `/api/device/v1/tickets?limit=20000&after=01j…` exactly as sent (if the server lives under a sub-path, include it).
- For GET, BODY is the empty string. Skew allowed: ±10 minutes.

Auth errors (the app must react):
| HTTP | code | Scanner action |
|---|---|---|
| 401 | `CREDENTIAL_INVALID` | credential revoked/expired → **wipe local data, return to enrollment screen** |
| 403 | `DEVICE_REVOKED`, `DEVICE_LOST` | same as above |
| 403 | `DEVICE_SUSPENDED` | stop scanning, show "Device suspended — contact supervisor"; keep data and queue |
| 401 | `SIGNATURE_STALE` | phone clock wrong → show warning, retry after updating offset from a heartbeat |
| 409 | – | device not assigned to an event |

## 3. Endpoints

| Method & path | Purpose |
|---|---|
| `GET config` | Signed ConfigBundle (renews the offline lease) |
| `GET tickets?limit=20000&after=<ticket_id>` | Full ticket download, keyset pages. Response: `{ rows, next_cursor, max_seq, columns }`. Loop until `next_cursor` is null. Save `max_seq` as the delta cursor. |
| `GET ticket-changes?since=<seq>` | `{ rows, max_seq, has_more }`. Upsert rows; repeat while `has_more`. |
| `GET admissions?since=<cursor>` | `{ rows: [[ticket_id, state("inside"/"outside"), last_device_id, last_event_at]], cursor }` — who is inside according to other devices. |
| `POST checkins` | `{ events: [CheckinEvent, …] }` (≤1000). Response `{ acked: [ids], rejected: {id: reason} }`. Delete **only** acked (and rejected) ids from the queue. |
| `POST heartbeat` | body: `battery_level`, `battery_charging`, `pending_queue_count`, `config_version`, `ticket_delta_seq`, `local_ticket_count`, `app_version`, `platform`, `force_sync_done`. Response: `{ server_time_ms, config_version, gate_id, event_id, force_sync, rotate_credential, lease_expires_at }`. If `config_version` or `gate_id` differ from local → refetch config. If `force_sync` → full re-download, then heartbeat with `force_sync_done: true`. If `rotate_credential` → call rotate. |
| `POST credential/rotate` | `{ token }` — replace stored token; the old one stops working immediately. |

Ticket row columns (arrays, not objects):
`[id, short_code, seat_group_id, ticket_type_id, status, credential_version, name, masked_phone, phone_hash, is_walkin, seat]`
(`seat` = the seat label in a numbered zone, e.g. `GA-01234`, else null; use the `columns` list, older servers omit it)

`phone_hash = sha256_hex(event.phone_salt + "+639XXXXXXXXX")` — used for offline lookup by phone.

## 4. ConfigBundle

```json
{ "payload": "<JSON string>", "kid": 3, "signature": "<base64 ed25519 signature of the payload string>" }
```
Verify with the `bundle` public key received at enrollment (trust-on-first-use over the LAN/TLS). Payload:

```json
{
  "v": 1, "issued_at": "...", "server_time_ms": 1764570000000,
  "device": { "id", "name", "type", "gate_id" (nullable), "staff_user_id", "lease_expires_at" },
  "event": { "id", "name", "status", "starts_at", "ends_at", "reentry_policy": "none|exit_scan_required|unlimited",
             "duplicate_window_seconds", "config_version", "phone_salt" } | null,
  "gates": [{ "id", "code", "name", "type": "entry|exit|entry_exit|internal_checkpoint", "status": "active|inactive" }],
  "seat_groups": [{ "id", "code", "name", "color", "status", "allow_walkin" }],
  "access": [{ "seat_group_id", "gate_id", "is_primary", "from": iso|null, "until": iso|null }],
  "ticket_types": [{ "id", "code", "name", "is_walkin", "reentry_allowed": bool|null }],
  "keys": [{ "kid", "purpose": "ticket|walkin", "public_key": base64, "status": "active|retired" }],
  "supervisors": [{ "user_id", "name", "pin_salt", "pin_hash", "iterations" }]
}
```

Supervisor PIN check (offline): `hex(PBKDF2-HMAC-SHA256(pin, utf8(pin_salt), iterations, 32 bytes)) === pin_hash`.

## 5. QR / barcode formats

**QR (primary)** — see `docs/qr-format.md`: `"K1." + base64url(message(57 bytes) ‖ ed25519_signature(64))`.
`message = ver(1)=1 | kid(1) | flags(1) | ticket_ulid(16) | event_ulid(16) | seat_group_ulid(16) | credential_version(u16 BE) | expires_at(u32 BE unix seconds)`. `flags & 1` = walk-in. ULIDs are 128-bit Crockford; render as **lowercase** 26-char strings.

**Code 128** — the ticket `short_code` (10 chars Crockford base32). Unsigned: valid only if present in the downloaded list.

**HID keyboard-wedge readers** type the code followed by a terminator (Enter by default).

## 6. Validation rules (same pipeline for camera, HID and manual lookup)

Order of checks — first failure wins:

1. Device lease expired (`now > device.lease_expires_at`) → `DENIED_LEASE_EXPIRED`
2. No gate assigned → `DENIED_NO_GATE`; device gate inactive → `DENIED_GATE_INACTIVE`
3. Parse input: `K1.` prefix → QR; else normalized `^[0-9A-Z]{10}$` → short code; else `DENIED_UNKNOWN`
4. QR: unknown kid or bad signature → `DENIED_SIGNATURE`; kid purpose `walkin` but walk-in flag not set, or seat group not `allow_walkin` → `DENIED_SIGNATURE`; event_id ≠ config event → `DENIED_WRONG_EVENT`; `expires_at` past → `DENIED_EXPIRED`
5. Short code not in local list → `DENIED_UNKNOWN`
6. Local ticket row (if present): status ≠ active → `DENIED_STATUS`; QR credential_version < local credential_version → `DENIED_STATUS` (superseded QR). A signed QR not yet in the local list is accepted using the payload's seat group.
7. Seat group: from local row, else from QR.
8. Gate type `exit` → direction `out`: `EXIT_OK` (mark ticket outside locally).
9. Gate access: the device gate must be in the seat group's access rows active now (`from ≤ now < until`, nulls open). Otherwise → `WRONG_GATE`, show the primary (else any) authorized gate: "Please direct the attendee to Gate X".
10. Duplicate / re-entry using local admission state (local scans + server `admissions` feed):
    - not yet admitted → `VALID`
    - already admitted & policy `unlimited` (or ticket type `reentry_allowed=true`) → `REENTRY_OK`
    - already admitted & policy `exit_scan_required` & state `outside` → `REENTRY_OK`
    - otherwise → `DUPLICATE` (show when and at which gate it was first admitted)

Admitting results: `VALID`, `REENTRY_OK`, `OVERRIDE_ADMITTED`. Supervisor override (after `WRONG_GATE` or `DUPLICATE`): supervisor PIN + mandatory reason → new event `OVERRIDE_ADMITTED` with `override_by`, `override_reason`, `overrides_checkin_id`.

## 7. CheckinEvent (upload format)

```json
{ "id": "<ULID generated on the phone, lowercase>", "event_id", "ticket_id"|null, "raw_code_hash": sha256_hex(input)|null,
  "input_method": "camera_qr|camera_code128|hid|manual_lookup", "direction": "in|out", "result_code": "...",
  "seat_group_id"|null, "assigned_gate_id"|null (primary gate of the seat group), "scanned_gate_id", "operator_user_id"|null,
  "override_by"|null, "override_reason"|null, "overrides_checkin_id"|null,
  "device_scanned_at": <unix ms>, "config_version": <int> }
```
Every attempt (including denied) is recorded and queued. The queue is durable (IndexedDB) and entries are removed only after the server acks them.
