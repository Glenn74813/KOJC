# Cloud server (Ubuntu VPS) — beginner guide

The cloud server runs the **same Laravel app** for online registration, the admin, SMS/email and (later) payments.
It is the master before and after the event, and the only place the **ticket signing key** lives.

## 1. Create the server

- Ubuntu 24.04 LTS VPS, 4 vCPU / 8 GB RAM / 80 GB SSD to start (e.g. DigitalOcean, Linode, Vultr — Singapore region
  for low latency to the Philippines).
- Point DNS `ems.kojc.ph` → the VPS IP.

## 2. Provision with Laravel Forge (or Ploi)

Forge/Ploi install and manage nginx, PHP, MySQL, Redis, SSL, queues and the scheduler for you.

1. Connect your server provider and create a server: **PHP 8.3**, **MySQL 8**, Redis.
2. **Sites → New site** `ems.kojc.ph`, project type Laravel, **web directory `/app/public`** (the Laravel app
   lives in the `app/` folder of this repository).
3. Connect the Git repository; set the deploy script to:

   ```bash
   cd /home/forge/ems.kojc.ph/app
   git pull origin $FORGE_SITE_BRANCH
   $FORGE_COMPOSER install --no-dev --no-interaction --prefer-dist --optimize-autoloader
   npm ci && npm run build
   $FORGE_PHP artisan migrate --force
   $FORGE_PHP artisan config:cache && $FORGE_PHP artisan route:cache && $FORGE_PHP artisan view:cache
   $FORGE_PHP artisan horizon:terminate
   ```
4. **SSL → Let's Encrypt** for `ems.kojc.ph`.
5. **Environment**: start from `app/.env.example` and set:
   - `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://ems.kojc.ph`, `EMS_ORIGIN=cloud`, `SESSION_SECURE_COOKIE=true`
   - `APP_KEY` (`php artisan key:generate --show`), `EMS_BLIND_INDEX_KEY` and `EMS_SYNC_SECRET`
     (`openssl rand -hex 32`). **Write these down safely** — the on-site servers need the same three values.
   - DB/Redis credentials from Forge, `QUEUE_CONNECTION=redis`, `CACHE_STORE=redis`, `SESSION_DRIVER=redis`
   - `SMS_DRIVER=semaphore`, `SEMAPHORE_API_KEY`, `SEMAPHORE_SENDER_NAME` (approved sender name)
   - `TURNSTILE_SITE_KEY`, `TURNSTILE_SECRET_KEY`: Cloudflare dashboard → Turnstile → Add widget (hostname
     `ems.kojc.ph`, mode Managed). Turns on the "Verify you are human" check on registration and ticket resend.
   - `MAIL_MAILER=ses` (or mailgun) and its credentials
   - `SENTRY_LARAVEL_DSN` for error monitoring
   - Reverb: `BROADCAST_CONNECTION=reverb`, `REVERB_*` and `VITE_REVERB_HOST=ems.kojc.ph`, `VITE_REVERB_PORT=443`,
     `VITE_REVERB_SCHEME=https`
6. **Daemons**: add `php artisan horizon` and `php artisan reverb:start --host=0.0.0.0 --port=8080`
   (Forge has a one-click Reverb option which also configures nginx for WebSockets).
7. **Scheduler**: enable it (runs `php artisan schedule:run` every minute).
8. First-time setup over SSH:

   ```bash
   cd ~/ems.kojc.ph/app
   php artisan db:seed --force                      # roles + first Super Admin (change its password!)
   php artisan ems:keys:generate ticket             # the ONLY ticket signing key
   php artisan ems:keys:generate bundle
   php artisan ems:keys:generate walkin             # optional, for walk-ins handled on the cloud
   ```
   Keys are saved in `storage/keys/` (mode 600). **Back them up offline** (encrypted USB in a safe):
   losing the ticket key means re-issuing every ticket.

## 3. Backups

- Forge/Ploi **Database backups**: daily to S3-compatible storage (e.g. DigitalOcean Spaces), keep 30 days.
- Before the registration cutoff and after the post-event sync, take an extra manual backup.
- Back up `storage/keys/` and `.env` separately (not in the database backup).

## 4. Security checklist

- SSH keys only, no password login; enable the firewall (allow 22, 80, 443).
- `APP_DEBUG=false`. Rotate the seeded admin password; enable 2FA for Forge/Ploi.
- Public endpoints are rate-limited: registration 300/min per IP (shared church or mobile networks) and 5/min per
  mobile number, resend 60/min per IP and 3/min per contact, enrollment 10/min per IP (`EMS_LIMIT_*` to change).
- `CORS_ALLOWED_ORIGINS`: the scanner site's address, so only it may call the device API from a browser.
- Device API limits: 600/min per phone key and 6,000/min per IP (`EMS_LIMIT_DEVICE_API_PER_KEY` / `_PER_IP`).
- Bots: set the Turnstile keys (above). Registration and resend then need a passed Cloudflare check; if Cloudflare
  cannot be reached the form refuses rather than letting bots through.
- Only `Super Admin`/`Event Admin` get `attendees.export`; every export is audited.

## 5. Monitoring

- **Laravel Pulse** at `/pulse` (Super Admin only) for slow queries, queues and exceptions.
- **Horizon** at `/horizon` for SMS/email queues.
- **Sentry** for errors (set `SENTRY_LARAVEL_DSN`).
