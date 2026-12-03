# Security review and VAPT — 2026-12-02

Scope: the Laravel app (`app/`), the scanner PWA dependencies, the production configs in `deploy/`, and live,
non-destructive tests against the **local** dev stack (http://localhost:8100). The public Cloudflare demo was not
attacked. Nothing was changed.

Method: configuration review, `composer audit` / `npm audit`, code review of authorization, device/sync APIs,
uploads, exports, XSS and SQL, and live probes (unauthenticated access, exposed files, CSRF, login lockout,
enrollment brute force, API auth, error output).

## Summary

| # | Severity | Finding | Status |
|---|---|---|---|
| H1 | **High** | A device can post check-ins for any event/ticket and name any user as override approver | **Fixed** |
| M1 | Medium | Device request signature is optional (enroll without a public key → bearer token only) | **Fixed** |
| M2 | Medium | Supervisor PIN hashes are sent to every device and crack offline in minutes | **Mitigated** (see below) |
| M3 | Medium | CSV exports allow formula injection (names from the public form) | **Fixed** |
| M4 | Medium | Sync bundle export contains every user's password hash and roles (Event Admin can download it) | **Fixed** (bundles encrypted) |
| M5 | Medium | No security headers in production nginx (HSTS, clickjacking, nosniff, referrer) | **Fixed** |
| M6 | Medium | Build-tool npm advisories (vite, rollup, postcss, axios…) — 2 critical, 9 high, mostly dev-time | **Fixed** (0 left) |
| L1 | Low | Registration reveals "this mobile number is already registered" | Open |
| L2 | Low | Behind the Cloudflare tunnel all clients share one IP → per-IP limits become global | Open (demo) |
| L3 | Low | Device API rate limit keyed on a client-supplied header | Open |
| L4 | Low | Ticket links never expire and keep working after a reissue | Open |
| L5 | Low | Sync HMAC requests replayable within 5 min; import not restricted to the URL's event | Open |
| L6 | Low | Session cookie has no `Secure` flag (`SESSION_SECURE_COOKIE` not set in production env) | **Fixed** (env templates) |
| L7 | Low | Cloudflare demo runs `APP_DEBUG=true`: `/api/*` errors return stack traces with server paths, reachable without passcode via the scanner site | Open (demo) |
| I | Info | No 2FA; mixed password policy (10 vs 8 chars); no per-IP login limit across emails; seeders create `password123` / PIN `123456`; `.env.example` has `REVERB_APP_SECRET=change-me`; `deploy/cloud/README.md` still said registration limit 10/min/IP (corrected) | — |

## Details and fixes

**H1 — cross-event check-in injection** (`app/Actions/Checkins/IngestCheckins.php:84-90`). Rows are accepted when the
`event_id` exists; nothing checks that it is the device's assigned event, that `ticket_id` belongs to it, or that
`override_by` holds `checkins.override`. A device enrolled for event A (or a stolen phone/token) can mark event B's
tickets "inside", causing false duplicates at the gates and falsified reports.
Fix: require `event_id === device's current assignment`, reject tickets not in that event (one `whereIn`), validate
`override_by` permission.

**M1** — `DeviceApiController.php:29` (`public_key` nullable), `AuthenticateDevice.php:35`. Fix: require and validate a
P-256 key at enrollment; deny when missing.

**M2** — `ConfigBundleBuilder.php:92-107`: PBKDF2 100k over 6–8 digit PINs. Fix: send a per-event/per-device derived
verifier instead of the PIN hash, lock out after failed attempts in the PWA, rotate PINs per event.

**M3** — `ReportController.php:92-93,108`, `AttendeeImporter.php:184`. Fix: prefix `'` to cells starting with
`= + - @ TAB CR` in one CSV helper used everywhere.

**M4** — `SyncBundle.php:38,122-123`. Fix: drop `password`, `scanner_pin_*` from bundles (or encrypt bundles with
`EMS_SYNC_SECRET` and limit `sync.manage` to Super Admin).

**M5** — `deploy/onsite/nginx/templates/default.conf.template` (and the cloud nginx). Add:
`Strict-Transport-Security`, `X-Frame-Options: DENY` (or CSP `frame-ancestors 'none'`),
`X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`, `server_tokens off`.

**M6** — `cd app && npm audit fix` (non-breaking) then rebuild; affected packages are build tools plus axios in the
browser bundle. `composer audit`: no advisories. Scanner: 0 vulnerabilities.

**L1** — `RegisterAttendees.php:42-43`. **L2** — configure trusted proxies and use `CF-Connecting-IP`.
**L3** — `AppServiceProvider.php:79`, key on the authenticated device. **L4** — add a reissue/QR version to the signed
ticket URL. **L5** — nonce cache for sync requests; scope imports to `{event}`. **L6** — set
`SESSION_SECURE_COOKIE=true` in production. **L7** — set `APP_DEBUG=false` for the demo, or accept that demo errors
leak paths.

## Verified as working (live tests on localhost)

- Admin pages redirect to `/login` without a session; `/pulse` 403; Horizon is locked to Super Admin outside `local`.
- `.env`, `.git`, `composer.json`, logs and `storage/keys` are not served.
- Login: CSRF enforced (419 without token); lockout after 5 tries ("try again in 49 seconds").
- Device enrollment: 429 after 10 bad pairing codes per minute; codes revoked after 5 failures.
- Device API: 401 `CREDENTIAL_INVALID` with a bad token. Sync API: 401 `SYNC_UNAUTHORIZED` without a signature.
- Public 404s show no stack traces; `expose_php=Off` in the production image.

## Verified in code

Every admin action checks a permission/policy and scopes child ids to the event (including bulk ticket move/gate);
no mass assignment on public registration; resend answers the same either way; poster upload is jpg/png/webp only on a
private disk with `nosniff`; no XSS via `dangerouslySetInnerHTML` or `{!! !!}` with user data; no request input in raw
SQL; no secrets committed to git.

## Fixes applied (2026-12-02)

| # | What changed | Tests |
|---|---|---|
| H1 | `IngestCheckins` stores a scan only if the device is (or was) assigned to that event, the ticket belongs to the event, and `override_by` holds `checkins.override` or is Super Admin. Earlier assignments still count, so an offline queue from a previous event uploads. | `IngestTest`: cross-event, foreign ticket, unauthorized approver |
| M1 | Enrollment requires a valid ECDSA P-256 public key; `AuthenticateDevice` refuses keyless devices ("Re-enroll this device"). The scanner app always sent one, so real phones are unaffected. | `EnrollmentTest` |
| M2 | New/changed PINs use 600,000 PBKDF2 rounds (per-user `scanner_pin_iterations`; older PINs keep 100,000 until reset) and may be 6–12 digits. The phone locks overrides after 5 wrong PINs (1 min, doubling to 15 min, survives restarts). Combined with H1, a cracked PIN no longer lets another event's device approve overrides. **Limit:** any PIN that can be checked offline can be brute-forced by whoever holds the phone; use 8+ digit PINs and reset them after each event. | `AdminPagesTest`, scanner `sync.test.ts` |
| M3 | `App\Support\Csv` prefixes `'` to cells starting with `= + - @ TAB CR` (plain numbers such as `+639…` untouched); used by every CSV export and the import report. | `tests/Unit/CsvTest.php` |
| M4 | Sync bundles are encrypted at rest (libsodium secretstream, key derived from `EMS_SYNC_SECRET`), file extension `.kems`. Downloaded files and USB copies are unreadable and tamper-evident without the servers' secret; old unencrypted bundles still import (HMAC-checked). | `SyncBundleTest` (encrypted, wrong secret, tampered, truncated) |
| M5 | `SecurityHeaders` middleware on every Laravel response (nosniff, `X-Frame-Options: DENY`, CSP `frame-ancestors 'none'`, Referrer-Policy, Permissions-Policy, COOP; HSTS over HTTPS in production). On-site nginx: `server_tokens off` and the same headers on the static scanner app (config checked with `nginx -t`). | `SecurityHeadersTest` |
| M6 | `npm audit fix` (lockfile only, no version range changes): 0 advisories; build passes. | — |
| Bots | Cloudflare Turnstile on public registration and ticket resend (`TURNSTILE_SITE_KEY` / `TURNSTILE_SECRET_KEY`; off when empty). Token checked server-side, single-use; fails closed when Cloudflare is unreachable. | `TurnstileTest` |
| L6 | `SESSION_SECURE_COOKIE=true` in `deploy/onsite/.env.example` and the cloud guide. | — |

Full suites after the fixes: PHP 156 passed, scanner 61 passed. Still open: L1–L5, L7 and the Info items.
