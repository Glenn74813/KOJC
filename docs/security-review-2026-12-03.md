# Security review and VAPT — 2026-12-03

Follow-up to `security-review-2026-12-02.md`, covering everything added since: the separate registration site and
the avtechsolutionsph.tech demo domains, Cloudflare Turnstile with the "I'm not a robot" tick, selfies, group tickets,
device key rotation/renewal, and the login show/hide password.

**Scope:** the Laravel app (`app/`), the scanner PWA (`scanner/`), the Cloudflare demo (`cloudflare/`), and live,
non-destructive tests against the demo sites (`kojc-demo`, `kojc-registration`, `kojc-scanner`
`.avtechsolutionsph.tech`) and the local dev stack. No load or flood tests. Every test registration was designed
to be refused, and none was created (checked).

**Method:** dependency audits, configuration and header review, bypass attempts on the admin passcode and the
registration-site routing, the Cloudflare tunnel, CSRF and the human check, tampered signed links, the device API,
malformed input, and checks for information leaks.

## Summary

| # | Severity | Finding | Where |
|---|---|---|---|
| N1 | **Medium** | Public registration and resend crash (HTTP 500) when the phone/contact field is sent as a list instead of text | `AppServiceProvider` rate limiters |
| N2 | **Medium** (demo) | Demo runs `APP_ENV=local` and `APP_DEBUG=true` on public domains: crashes and some 404s return stack traces with server paths (was L7, now more exposed) | `app/.env` (demo PC) |
| N3 | **Medium** (demo) | Horizon (queue dashboard) opens without a login in `local` mode: anyone with the site passcode (a client) can read queue and job data | `/horizon` on the admin site |
| N4 | Low | Build and deploy tools have advisories; most relevant: `wrangler` (OS command injection in `pages deploy`), plus `sharp`, `undici`, `ws` | `cloudflare/`, dev dependencies of `app/`, `scanner/` |
| N5 | Low (demo) | No HSTS on the admin and registration sites (the app only sends HSTS in production) | demo |
| N6 | Low (demo) | `X-Powered-By: PHP/8.3.x` header on the registration site (the dev server; the production image has `expose_php=Off`) | demo |
| N7 | Info | Device API answers `Access-Control-Allow-Origin: *`. It uses bearer tokens, not cookies, so other sites gain nothing without a stolen token; it could still be limited to the scanner origin | `config/cors.php` |

Still open from 2026-12-02: **L1** ("this mobile number is already registered"), **L3** (device API rate limit keyed on
the `X-Device-Id` header), **L4** (ticket links never expire), **L5** (sync request replay window). **L2** (shared IP behind
the tunnel) appears resolved, because the gateway forwards `CF-Connecting-IP` as `X-Forwarded-For` and the app trusts the
Docker proxy range, but this was not verified live.

## Details

**N1 — 500 on malformed input** (`app/Providers/AppServiceProvider.php`, `public-registration` and `ticket-resend`
limiters). The limiters run before validation and cast `leader.phone` / `contact` with `(string)`. A JSON body like
`{"leader":{"phone":{"x":1}}}` raises "Array to string conversion". Combined with N2 this returns a stack trace.
Every other malformed body tested (strings for arrays, nested arrays, broken JSON, huge keys) gets a proper 422.
Fix: only use the value when `is_string()`.

**N2 — debug mode on the demo.** `APP_DEBUG=true` turns any exception into a JSON or HTML trace with file paths (`/repo/app/…`),
e.g. the N1 crash and `POST /api/sync/v1/events/x/pull` (404). Fix: run the demo with `APP_ENV=production`,
`APP_DEBUG=false` (and `SESSION_SECURE_COOKIE=true`). This also fixes N3, N5 and the Horizon/Telescope local-mode defaults.

**N3 — Horizon without login.** In `local` mode Horizon ignores its `viewHorizon` gate. `/horizon` and `/horizon/api/*`
answered 200 without a session locally, and on the demo they are behind the site passcode only. Fix: N2, or check the gate
in every environment.

**N4 — tool advisories.** `npm audit --omit=dev` is clean for `app/`, `scanner/` and `cloudflare/`, and `composer audit` is
clean. The advisories are in linting (`typescript-eslint`/`minimatch`/`brace-expansion`), the PWA build
(`vite-plugin-pwa`/`workbox-build`/`glob`) and `wrangler` 4 (`miniflare`, `sharp`, `undici`, `ws`, `zod`). None ships to
users, but `wrangler` runs on the deploy PC with our own arguments. Fix: `npm audit fix` in each folder (non-breaking
fixes available), then redeploy.

## Verified as working (live, 2026-12-03)

- **Admin passcode:** 14 bypass attempts on kojc-demo (`/login`, `/LOGIN`, `//login`, `/e/%2e%2e/login`, `/e/../login`,
  `/build/../login`, `/horizon`, `/telescope`, `/pulse`, `/config/users`, `/api/device/v1/config`, `/up`, query tricks)
  all returned 401.
- **Registration site:** every staff path, including encoded traversal (`/e/%2e%2e/dashboard`, `/t/../login`,
  `/build/../login`), redirects to the admin site. No open redirect: `//evil.example/…` stays on kojc-demo.
- **HTTPS:** plain HTTP is redirected (301) on all three domains. Cookies are `Secure; HttpOnly; SameSite=Lax`.
- **Cloudflare tunnel:** going around the sites straight to the tunnel returns 403, also with a guessed gateway key.
- **Human check:** registration and resend without the tick or token are refused. A forged Turnstile token is refused
  ("We could not confirm you are human"). Without a CSRF token the answer is 419. No test data was created.
- **Signed links:** tampered or missing signatures on ticket and confirmation pages return 403/404.
- **Device API:** without a token or with a fake one: 401 `CREDENTIAL_INVALID`. Enrolling without a valid P-256 key: 422.
  Sync API without an HMAC signature: refused.
- **Headers:** `X-Frame-Options: DENY`, CSP `frame-ancestors 'none'`, `nosniff`, Referrer-Policy, Permissions-Policy and COOP
  on app pages; HSTS on the scanner site.
- **Locally:** the selfie route and admin pages redirect to login without a session; private storage (`/storage/...`) returns
  403; Telescope is not installed; Pulse returns 403.

## Verified in code (new features)

- **Selfies:** upload limited to jpg/png/webp, at most 8 MB and 48 MP. The image is re-drawn (polyglot files and metadata
  such as GPS are dropped) and stored encrypted on the private disk. It is shown only to staff with `attendees.view_pii`,
  scoped to the event, and every view is audited.
- **Device keys:** an expired key can only call `credential/rotate`, only after a valid signature and only inside an
  admin-opened renewal window. Lost and revoked phones cannot renew.
- **Group tickets:** resend sends the group QR only to the contact that asked, and only if that person still has an active
  ticket. Delivery recipients are set by the server, never by the request.
- **Show password:** client-side only (`type=text`/`password`), with nothing sent or stored.

## Recommended order

1. N1 (small code fix) and N2/N3 (demo `.env`: `APP_ENV=production`, `APP_DEBUG=false`), before the client gets the
   passcode.
2. N4: `npm audit fix` in `cloudflare/`, `app/` and `scanner/`, then redeploy.
3. Then L4 (ticket link expiry/version) and L3 (rate limit by authenticated device).

## Fixes applied (2026-12-03)

| # | What changed | Verified |
|---|---|---|
| N1 | Rate limiters and phone validation only treat text as a phone number/contact; lists get a normal 422. | `SecurityReviewFixesTest`; live: 422 |
| N2 | Demo runs `APP_ENV=staging`, `APP_DEBUG=false`, `LOG_LEVEL=info` (app restarted: `artisan serve` keeps the environment it started with). | live: errors return no trace |
| N3 | Follows from N2: Horizon checks its gate outside `local` (Super Admin only). | test; locally 403 without login |
| N4 | `app/`: `npm audit fix` (0 advisories). `cloudflare/`: wrangler 4.50 → 4.170 (the `pages deploy` command injection and sharp/undici advisories fixed; deploy re-tested). **Accepted:** `ws` inside miniflare (wrangler's local simulator, never run here; the only fix is wrangler 3), and `scanner/` glob/minimatch in `vite-plugin-pwa`'s build step (the fix is a downgrade to the previous major). Both are build/deploy time only. | `npm audit` |
| N5 | HSTS on every HTTPS request outside local/testing (was production only). | live header |
| N6 | `X-Powered-By` removed in `SecurityHeaders`; `expose_php = Off` in the dev PHP image (applies on the next image build). | test; live header gone |
| N7 | `config/cors.php`: API only, no credentials, origins from `CORS_ALLOWED_ORIGINS` (demo: the scanner sites). | live: another origin gets no CORS header |
| L3 | Device API limit per phone key (hashed bearer token, `EMS_LIMIT_DEVICE_API_PER_KEY`, 600/min) plus a per-IP backstop (`_PER_IP`, 6,000/min), not per the `X-Device-Id` header. | `SecurityReviewFixesTest` |
| L4 | Ticket links carry the QR version (`v`). After a reissue the old link shows "This ticket link is no longer valid" (410) instead of the dead QR. Links sent before this change have no `v` and keep working. Ticket links still do not expire, on purpose: attendees open them at the gate. | `SecurityReviewFixesTest` |
| L5 | A signed sync **import** is accepted once (signature cached 10 min); a replay gets `SYNC_REPLAYED`. Reads are not limited (two identical reads in the same second sign alike). | `SecurityReviewFixesTest` |

Still open, by choice: **L1**. "This mobile number is already registered" tells someone that a number is registered.
Hiding it would leave real attendees unsure whether they are registered. Their tickets are protected by signed links
and resends go only to the registered contact. Revisit if number enumeration becomes a concern.

## Re-test (2026-12-03, afternoon)

Automatic checks added: `make check` (Pint, Larastan, all tests, types, lint, runtime audits), an optional pre-commit
hook (`make hooks`), and the same steps in GitHub Actions. GitHub cannot run them at the moment: the account is locked
over billing, so every run since the project started failed before starting.

`MalformedInputTest` sends 485 wrong-type and oversized values to registration, resend, login, device enrollment,
check-in upload and heartbeat. It found three more crashes, now fixed:
- enrollment with `public_key` as a list;
- a check-in with a list as the scan id;
- a scan time the database cannot store (`true`, 1970). Impossible phone clock times are now replaced by the arrival
  time, and the scan is kept, not dropped.

Live re-test of the demo sites: 23 of 23 checks pass. They cover passcode bypasses, routing between the sites, the tunnel,
the device API, malformed input (including the new fixes), the human check, CSRF, signed links, HSTS, `X-Powered-By`,
CORS and stack traces. Dependency audits of the runtime packages (composer, app, scanner, cloudflare): 0 advisories.
