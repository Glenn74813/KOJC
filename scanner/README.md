# KOJC EMS — Scanner PWA

Offline-first gate scanner. Phones validate tickets **locally** (Ed25519-signed QR + downloaded
ticket list + signed event config) and sync with the on-site server over the staff LAN when it
is reachable. Scanning never waits for the network. The contract with the server is
[`docs/device-api.md`](../docs/device-api.md).

## Run in development

```bash
cd scanner
npm install
npm run dev          # http://localhost:5173
npm test             # Vitest (jsdom + fake-indexeddb)
npm run build        # tsc -b + vite build + service worker (dist/)
```

The backend (Laravel) runs at `http://localhost:8100`. You have two options:

1. **Use the Vite proxy (default).** `vite.config.ts` proxies `/api` to `http://localhost:8100`
   (override with `VITE_DEV_API=http://host:port npm run dev`). Leave the enrollment screen's
   server address at its default (`window.location.origin`, i.e. `http://localhost:5173`).
2. **Talk to the backend directly.** Type `http://localhost:8100` as the server address on the
   enrollment screen. This needs CORS for `/api/*` on the backend (Laravel's default allows it).

Enroll: in the admin, create a device pairing code for the event/gate, then type it on the phone
(`XXXX-XXXX-XXXX`; dashes, spaces, case and the look-alikes O/I/L are normalized).

## HTTPS is required for the camera on real phones

Browsers only expose the camera on a **secure context**: `https://…` or `http://localhost`.
A phone opening `http://192.168.x.x:5173` gets no camera (the app shows "Camera blocked: page
is not secure" and offers HID/manual entry instead). Options:

- Event day: serve the PWA from the on-site server behind nginx with TLS (see `deploy/onsite`).
  Install the on-site CA on the phones or use a real certificate for a LAN hostname.
- Development on a phone: run Vite with HTTPS (e.g. add `@vitejs/plugin-basic-ssl` locally and
  `npm run dev -- --host`), or in Android Chrome enable
  `chrome://flags/#unsafely-treat-insecure-origin-as-secure` for your dev URL.

The service worker precaches the whole app shell, including the zxing WebAssembly decoder
(`assets/zxing_reader-*.wasm`), so after the first load the app opens and scans with **no
network at all**. The WASM is bundled from `node_modules` — it is never fetched from a CDN.

## Supported inputs and formats

| Input | Format | Notes |
|---|---|---|
| Camera | **QR code** (`K1.` signed payload) | Primary. Verified offline with Ed25519. Works for tickets not yet in the local list (seat group taken from the signed payload). |
| Camera | **Code 128** (10-char short code) | Unsigned: accepted only if the short code exists in the downloaded list. |
| HID barcode reader | QR or Code 128 | Keyboard-wedge mode only (see below). |
| Manual | Typed short code, or Lookup by name / mobile number | Recorded as `manual_lookup`. Phone lookup uses the salted hash, no phone numbers are stored on the device. |

Camera decoding uses the native `BarcodeDetector` when it supports both QR and Code 128 (Android
Chrome), otherwise the `barcode-detector` ponyfill (zxing-cpp WebAssembly; iOS Safari, Firefox,
desktop). The engine in use is shown in the corner of the camera view (`native` / `wasm`).

All inputs go through the same `validate()` pipeline (`src/core/validate.ts`), which implements
§6 of the contract in order. Every attempt — admitted or denied — is queued durably in IndexedDB
and removed only when the server acknowledges (or explicitly rejects) it.

## HID barcode reader setup

1. Put the reader in **USB HID / Bluetooth HID keyboard** ("keyboard wedge") mode.
2. Configure the **suffix = Enter** (CR). Tab, or no suffix, can be selected in
   *Settings → Barcode reader*.
3. Disable any prefix, and set the keyboard language to US.
4. Open *Settings → HID test*, focus the field and scan: the exact characters the reader typed
   are shown (e.g. `"ABCD234567" + Enter (10 chars)`). If characters are missing or wrong, fix the
   reader's keyboard layout.
5. The listener is global (works on every screen, no field needs focus). It treats a burst of keys
   as a scan only if every key arrives within *Max gap between keys* (default 50 ms), so normal
   typing in search fields is not captured. Slow Bluetooth readers may need 80–100 ms.

## Sync behaviour (summary)

- Enrollment creates a non-extractable ECDSA P-256 key (WebCrypto). The `CryptoKey` object is
  stored in IndexedDB; only the public key (SPKI) leaves the phone. Every API request is signed
  (`METHOD\nPATH?QUERY\nTIMESTAMP\nsha256(BODY)`, raw r‖s) — verified against the PHP verifier.
- Full ticket download in pages of 20,000, written in chunks with a progress counter; old rows
  are purged only after a complete re-download, so scanning keeps working during a re-sync.
- Every ~5 s: upload queue (batches of 500). Every ~15 s: ticket changes + admissions feed.
  Every ~30 s: heartbeat (battery only when `navigator.getBattery` exists — never invented;
  config/gate changes, `force_sync`, `rotate_credential`, lease renewal, server clock offset).
- `CREDENTIAL_INVALID` / `DEVICE_REVOKED` / `DEVICE_LOST`: tickets, admissions, config, token and
  device key are wiped and the phone returns to the enrollment screen. **Unsynced scans are kept**:
  the enrollment screen shows "N scans from a previous enrollment were not uploaded" with an
  *Export scans (JSON)* button, and after re-enrollment they are uploaded with the new
  credential. *Limitation:* the server records `device_id` from the authenticated device, so those
  scans are attributed to the re-enrolled device record, not the old one.
- `DEVICE_SUSPENDED`: scanning stops ("Device suspended — contact supervisor"); data and queue kept.
- Lease expired: every scan returns `DENIED_LEASE_EXPIRED` until a heartbeat/config renews it.
- *Settings → Server*: main + backup server URL and a "Use backup server" switch for failover.

## Code layout

```
src/core/    pure logic (no DOM, no Dexie): qr.ts, verify.ts, validate.ts, resultCodes.ts, pin.ts, phone.ts
src/db/      Dexie schema (tickets, scanQueue, admissions, meta, deviceKey), queue + ticket helpers
src/sync/    api client (request signing), enrollment, sync engine
src/input/   camera (CameraScanner + detector), HID listener, input router, sounds/vibration
src/state/   ScannerRuntime: in-memory config + the single scan pipeline (submit/override)
src/ui/      screens: Enroll, Scan, Lookup, Status, Settings, result overlay, override modal
```

## Manual device-test checklist

Run on each pilot phone before the event. Tick per device/browser.

| # | Test | Android Chrome | iOS Safari |
|---|---|---|---|
| 1 | Open the PWA over HTTPS, *Add to Home Screen*, reopen from the icon | ☐ | ☐ |
| 2 | Enroll with a pairing code; ticket download completes (count on Status) | ☐ | ☐ |
| 3 | Airplane mode → close and reopen the app → it still opens and scans | ☐ | ☐ |
| 4 | QR printed on **paper** (normal light) → VALID green + beep + vibration | ☐ | ☐ (no vibration on iOS) |
| 5 | QR shown on **another phone's screen** (max brightness) | ☐ | ☐ |
| 6 | **Code 128** short code from the printed ticket / wristband | ☐ | ☐ |
| 7 | **Low light** (venue tunnel / evening); try with torch from another phone | ☐ | ☐ |
| 8 | Same ticket twice → orange DUPLICATE with time/gate of first admission | ☐ | ☐ |
| 9 | Ticket for another gate → amber "VALID TICKET — WRONG GATE" + correct gate | ☐ | ☐ |
| 10 | Supervisor override after wrong gate (PIN + reason) → green OVERRIDE | ☐ | ☐ |
| 11 | **Camera permission denied** → clear guidance, HID/manual still work; re-allow via site settings | ☐ | ☐ |
| 12 | HID reader (USB-OTG / Bluetooth): Settings → HID test shows the exact code; scan from Scan screen | ☐ | ☐ (Bluetooth only) |
| 13 | Lookup by name and by mobile number; pick → result screen | ☐ | ☐ |
| 14 | Offline scans → reconnect → "unsynced" counter drops to 0 | ☐ | ☐ |
| 15 | Cancel a ticket in admin → after sync, scanning it is DENIED (not active) | ☐ | ☐ |
| 16 | Change the phone's gate in admin → banner updates within ~30 s | ☐ | ☐ |
| 17 | Revoke the device in admin → phone returns to enrollment, data wiped | ☐ | ☐ |
| 18 | Sound/vibration toggles; screen stays readable in sunlight | ☐ | ☐ |
