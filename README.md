# KOJC Event Management System (EMS)

An offline-first event registration and gate admission platform for the 75,000-seat KOJC arena.
Event-day check-in works with **zero internet**: scanner phones validate tickets locally and sync to an on-site server over a staff-only LAN.

- Specification: `KOJC_EMS_CLAUDE_CODE_PROMPT (1).md` + `KOJC_EMS_FEATURE_ADDENDUM.md`
- Plan (schema, milestones, decisions): [docs/00-plan.md](docs/00-plan.md) · [Architecture](docs/architecture.md)
- Scanner contract: [docs/device-api.md](docs/device-api.md) · [QR format](docs/qr-format.md) · [Offline limitations](docs/offline-risk.md)
- Operations: [Event-day runbook](docs/event-day-runbook.md) · [On-site servers](deploy/onsite/README.md) · Settings: admin → **Configuration** · [Cloud server](deploy/cloud/README.md) · [Load tests](docs/load-test.md)

## Repository layout

| Folder | What it is |
|---|---|
| `app/` | Laravel 12 + Inertia + React/TypeScript: admin, public registration, device API, kiosk |
| `scanner/` | React/TypeScript PWA for gate scanning (Vite, vite-plugin-pwa, Dexie/IndexedDB) |
| `deploy/dev/` | Docker Compose for **local development** |
| `deploy/docker/` | Production images (php-fpm app, nginx with the built scanner) |
| `deploy/onsite/` | Event-day Docker Compose: nginx, php-fpm, Horizon, Reverb, scheduler, MySQL main + replica, Redis |
| `deploy/cloud/` | Ubuntu VPS guide (Forge/Ploi) |
| `docs/` | Plan, architecture notes, runbooks |

## Local development (Docker)

You only need **Docker** and **make** on your machine. PHP 8.3, Composer, Node 22, MySQL 8 and Redis all run in containers, so your laptop matches production. You do not need to install them locally.

### First time

```bash
make setup
```

This builds the PHP image, starts MySQL/Redis/Mailpit, installs Composer and npm packages, creates `app/.env`, and runs migrations.

### Every day

```bash
make up
```

| Service | URL |
|---|---|
| Admin / public web | http://localhost:8100 |
| Scanner PWA (dev) | http://localhost:5181 |
| Mailpit (caught emails) | http://localhost:8026 |
| Reverb WebSockets | ws://localhost:8180 |
| MySQL (for a GUI client) | `127.0.0.1:33060`, user `kojc` / `secret`, db `kojc_ems` |

Stop with `make down`. Your database is kept in a Docker volume between restarts.

### Demo data

```bash
make shell
php artisan db:seed --class=DemoSeeder        # 1 event, 4 zones, 12 gates, 4 seat groups, 100k attendees (75k ticketed)
```

Local test logins (all use the password `password123`):

| Email | Role |
|---|---|
| `admin@kojc-ems.test` | Super Admin |
| `eventadmin@kojc-ems.test` | Event Admin |
| `registration@kojc-ems.test` | Registration Staff |
| `supervisor@kojc-ems.test` | Gate Supervisor (scanner override PIN `123456`) |

These are development accounts only — never use them on a real server. Generate signing keys once per database: `php artisan ems:keys:generate ticket`,
`… walkin`, `… bundle` (the DemoSeeder does this for you).

### Try the scanner

1. Admin → event → **Devices → Create pairing code**.
2. Open http://localhost:5181, leave the server address as is, type the code. All tickets download.
3. No camera on a laptop? Type a ticket code, use **Lookup**, or plug in a USB barcode reader.

### Test with a real phone (LAN mode)

```bash
make lan
```

Prints two addresses for your Wi-Fi (e.g. `https://192.168.1.17:9444` for the scanner, `:9443` for admin/kiosk).
Phones need HTTPS for the camera; the certificate is self-signed, so tap "Advanced → Proceed" once. Create a pairing
code under the event's **Devices** tab, enroll the phone, then issue a ticket at the **Walk-in kiosk** and scan the QR
straight off the screen. `make lan-stop` returns to the normal dev server.

### Tests

```bash
make test
```

This runs **Pest** (Laravel, against a real MySQL `kojc_ems_testing` database, including a multi-process
capacity race test) and **Vitest** (scanner, including a 100k-ticket performance test). GitHub Actions runs the same suites on every push (`.github/workflows/tests.yml`).

### Running artisan / composer / npm

```bash
make shell
```

This opens a shell inside the PHP container in `app/`, where you can run `php artisan …`, `composer …` or `npm …`.

### Ports already in use?

Copy `deploy/dev/.env.example` to `deploy/dev/.env` and change the ports.
