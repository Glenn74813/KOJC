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

## Online registration rush (2026-12-02)

Many attendees registering through the public form at the same moment (`tools/loadtest/registration.mjs`).
Setup: the development PC (6 cores, 22 GB), app in Docker served by PHP's built-in server with 12 worker processes and
OPcache, MySQL 8 in Docker, ticket emails queued (database queue), the load generator on the same PC. A separate test
database (`kojc_ems_load`) with the demo arena: GA numbered (44,200 seats), LB free seating (30,000).

| Run | People submitting at once | Zones | Registered | Failed | Per minute | Response time p50 / p90 / max |
|---|---|---|---|---|---|---|
| A | 50 | GA (numbered) | 3,000 | 0 | 2,750 | 1.0 s / 1.5 s / 2.2 s |
| B | 50 | GA + LB | 3,000 | 0 | 2,740 | 1.0 s / 1.6 s / 2.5 s |
| C | 200 | GA | 3,000 | 0 | 2,510 | 4.1 s / 6.3 s / 6.9 s |
| D | 200 | GA + LB | 3,000 | 0 | 3,420 | 3.3 s / 3.8 s / 4.4 s |
| E | 500 | GA + LB | 3,000 | 0 | 3,300 | 8.0 s / 8.9 s / 11.8 s |

After all runs (15,020 registrations): seat counters equal active tickets in every zone, no seat held twice, no
label used twice, every approved registration has its tickets, one ticket email queued per ticket.

What it means:
- Under overload nothing breaks or oversells: requests wait their turn and responses get slower.
- The limit on this PC is CPU (PHP ≈ 2.8 cores, MySQL ≈ 1.2 cores during run E), not the per-zone seat lock:
  one zone (A) and two zones (B) ran at the same speed.
- At ≈ 3,000 per minute, 75,000 registrations take ≈ 25 minutes on this PC. If they all arrive in the same minute,
  the last ones would wait far longer than browsers and Cloudflare (100 s) allow. For a launch of that size, use a
  production server sized for it (nginx + php-fpm with more workers on more cores, MySQL on its own resources) and
  measure again there with the same tool; open registration at an announced time and keep several zones open online.
- Registration limits: 300/min per IP and 5/min per mobile number (configurable, `EMS_LIMIT_*`), so shared mobile
  networks and Wi-Fi are not blocked. Raise the per-IP limit on the server under test, since the tool uses one IP.

Reproduce: start a test copy with its own database and raised limits, then
`node tools/loadtest/registration.mjs --base http://HOST:PORT --slug EVENT --count 3000 --concurrency 200 --zones GA,LB`.

Not yet measured (needs the pilot hardware): IndexedDB import time on low-end Android phones, Wi-Fi with 50 phones
at once, thermal printer throughput. Repeat these in the rehearsal and record them here.

## Reproduce

```bash
make shell
php artisan migrate:fresh --force && DEMO_LOADTEST=1 php artisan db:seed --class=DemoSeeder --force
```
Then create a pairing code (Admin → Devices) and either enroll the scanner PWA, or use the curl loop shown in the
commit history notes (`docs/device-api.md` describes every endpoint).
