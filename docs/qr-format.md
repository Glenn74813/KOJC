# QR credential format (v1)

```
payload = "K1." + base64url( message || signature )        ~165 characters

message (57 bytes, big-endian):
  0      ver                1 byte   = 1
  1      kid                1 byte   signing key id (cloud 1–127, on-site 128–255)
  2      flags              1 byte   bit0 = walk-in
  3      ticket_id         16 bytes  ULID (binary)
  19     event_id          16 bytes  ULID
  35     seat_group_id     16 bytes  ULID
  51     credential_version 2 bytes  increments on reissue; older QRs are rejected
  53     expires_at         4 bytes  unix seconds
signature = Ed25519(message) with the key `kid` (64 bytes)
```

- No personal data in the code. Gate permissions are **not** in the code; they come from the signed event config.
- ULIDs are rendered lowercase. PHP: `App\Services\Credentials\QrCodec`; TypeScript: `scanner/src/core/qr.ts`.
- Shared test vectors: `scanner/src/core/__fixtures__/qr-vectors.json` (regenerate with `php artisan ems:qr:vectors`);
  both Pest and Vitest check them, so the two implementations cannot drift.
- **Code 128**: the 10-character ticket `short_code` (Crockford base32), validated against the downloaded list.
