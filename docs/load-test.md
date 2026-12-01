# Performance & load test results

Measured on the development laptop (Docker, `php artisan serve` single process — slower than production nginx +
php-fpm). Data: `DEMO_LOADTEST=1 php artisan db:seed --class=DemoSeeder` (100,000 attendees).

| Check | Target | Result |
|---|---|---|
| Seed 100,000 attendees + signed tickets | — | ~41 s |
| Scanner full download, 100k tickets over HTTP (5 pages × 20k, gzip) | < 2 min on LAN | **3.3 s** server side, 6.4 MB gzipped |
| Same download into a real browser's IndexedDB (scanner PWA, desktop Chromium) | < 2 min | **≈ 10 s** end-to-end incl. enrollment |
| Local scan validation with 100k tickets on device (Vitest, fake-indexeddb) | < 300 ms | **< 300 ms** (asserted in `perf.test.ts`) |
| Check-in ingest, 10,000 events in 20 uploads of 500 | 417/min | **≈ 13,000/min** single process, 0 false conflicts |
| Cloud → on-site bundle for 100k attendees (streamed, PHP memory capped at 256 MB) | no memory blow-up | export 5 s (26 MB gz), import 46 s |
| Concurrent seat-group allocation (6 OS processes, capacity 10, 30 attempts) | never exceed | exactly 10 issued |

Not yet measured (needs the pilot hardware): IndexedDB import time on low-end Android phones, Wi-Fi with 50 phones
at once, thermal printer throughput. Repeat these in the rehearsal and record them here.

## Reproduce

```bash
make shell
php artisan migrate:fresh --force && DEMO_LOADTEST=1 php artisan db:seed --class=DemoSeeder --force
```
Then create a pairing code (Admin → Devices) and either enroll the scanner PWA, or use the curl loop shown in the
commit history notes (`docs/device-api.md` describes every endpoint).
