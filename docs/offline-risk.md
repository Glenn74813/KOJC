# Offline operation: limitations, lease policy and mitigations

The scanner must keep working with no network. That has unavoidable consequences, documented here honestly.

## 1. Two disconnected phones can admit the same ticket
Each phone decides from its own copy of the data. If phone A and phone B are both offline, a copied QR shown at both
will be admitted twice. **This cannot be prevented without connectivity.**

Mitigations:
- **Gate-specific seat groups**: a ticket is valid only at 1–2 gates, so a copy can only be used at those gates.
- **Staff LAN as the normal path**: when connected, phones pull "who is inside" every ~15 s, so a second scan anywhere
  shows DUPLICATE.
- **Detection**: on upload, the server flags `multi_device_admission` conflicts for supervisor review
  (Reports → Admission conflicts), with both scans, both devices and times.
- **Short offline windows**: the Devices page highlights phones that are offline or have unsynced scans.

## 2. Revocations and changes reach a disconnected phone late
Cancellations, refunds, reissues, gate changes and device revocations are pulled when a phone reconnects:
ticket changes (`ticket-changes?since=`), configuration (version check on each heartbeat) and device status
(HTTP 401/403 → the phone wipes its event data or locks).

Until then the phone uses what it has. Admissions of tickets that were already revoked are flagged as
`admitted_after_revocation` conflicts.

## 3. Device authorization lease
Every config fetch and heartbeat renews a **lease** (`events.device_lease_hours`, default **12 h**). When the lease
expires the phone refuses to scan (DENIED_LEASE_EXPIRED) until it reconnects.

Residual risk: a phone that is lost while disconnected can scan for up to the remaining lease time, and holds the
downloaded ticket list (names + masked phone numbers). Choose the shortest lease that covers your longest planned
offline period. For the main event we suggest **12 h** (doors-open to close plus margin).

## 4. Device credential storage
The device credential is a bearer token plus a **non-extractable** WebCrypto P-256 key that signs every request.
A copied token alone is useless. However, browser storage is **not** hardware-backed secure storage: someone who
controls the unlocked phone can use the app until the device is revoked or the lease expires.

## 5. Supervisor PIN on the phone
Overrides are authorized offline by checking a supervisor PIN against PBKDF2-SHA256 hashes (100,000 iterations) in the
signed config. A stolen phone could be used to brute-force a 6-digit PIN offline; the PIN only authorizes overrides on
scanner phones. Use 8-digit PINs for the main event and change them after it.

## 6. Code 128 barcodes are not signed
The short code is too short to carry a signature. Code 128 scans are accepted only if the code exists in the
downloaded list (and pass every other rule). The QR code is the primary, signed credential.

## 7. Walk-ins on event day
Walk-in tickets are signed on site with the **walk-in key** (never the cloud ticket key). Scanners only accept a
walk-in key signature on tickets flagged as walk-in, for seat groups that allow walk-ins. If an on-site PC is stolen,
revoke its walk-in key (mark it retired) and reissue walk-in tickets.

## 8. Unsynced scans after a wipe
If a phone is revoked/lost and later reconnects, it erases event data but **keeps its unsynced scan queue**. The
enrollment screen offers "Export scans (JSON)" and uploads them after re-enrollment; those scans are then attributed to
the re-enrolled device id.
