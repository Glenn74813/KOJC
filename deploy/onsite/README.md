# On-site servers (event day) — beginner guide

The on-site servers are the system of record **during** the event. They run on two mini PCs on a
**staff-only LAN/Wi-Fi** with no dependency on the internet. Scanner phones talk only to them.

```
   Staff Wi-Fi (no internet needed)
   ┌──────────────────────────────────────────────┐
   │  Main PC (onsite-main)      Backup PC (onsite-backup)
   │  nginx  app  horizon         same containers, standby
   │  reverb scheduler redis      mysql-replica  ◄── replicates ── mysql (main)
   │  mysql (primary)                                          │
   └───────▲───────────────▲──────────────────────────────────┘
           │ HTTPS          │ HTTPS
     scanner phones     admin laptops / kiosks / live dashboard
```

## What you need

| Item | Notes |
|---|---|
| 2 × mini PC | 8+ CPU threads, 16 GB RAM, 256 GB SSD, wired Ethernet, Ubuntu Server 24.04 LTS |
| UPS for each PC and the network switch/router | power cuts happen |
| Router + enterprise Wi-Fi access points | staff SSID only; isolate it from attendee Wi-Fi |
| Two DNS names | e.g. `ems.event.kojc.ph` (admin) and `scan.event.kojc.ph` (scanners) |
| A trusted TLS certificate for both names | phones need **HTTPS** for the camera and offline app (see step 4) |

## 1. Install Ubuntu and Docker (both PCs)

```bash
sudo apt update && sudo apt upgrade -y
curl -fsSL https://get.docker.com | sudo sh
sudo usermod -aG docker $USER   # log out and back in afterwards
```

Give each PC a **fixed IP** on the staff LAN (in the router's DHCP reservations), e.g.
main `192.168.10.10`, backup `192.168.10.11`.

## 2. Copy the project

```bash
git clone <your repository URL> kojc-ems
cd kojc-ems/deploy/onsite
cp .env.example .env
nano .env
```

Fill in `.env`:

- `APP_KEY`, `EMS_BLIND_INDEX_KEY`, `EMS_SYNC_SECRET` — **copy them from the cloud server's `.env`**. They must be
  identical, otherwise the on-site server cannot read the encrypted attendee data it imports.
- `DB_PASSWORD`, `DB_ROOT_PASSWORD`, `DB_REPL_PASSWORD`, `REVERB_APP_SECRET` — long random values
  (`openssl rand -hex 24`). Use the same values on both PCs.
- Main PC: `EMS_ORIGIN=onsite-main`, `DB_HOST=mysql`.
  Backup PC: `EMS_ORIGIN=onsite-backup`, `DB_HOST=mysql-replica`, `MAIN_DB_HOST=192.168.10.10`.

## 3. DNS on the staff network

Both names must resolve to the **main PC's** IP for devices on the staff Wi-Fi. In the router's
"local DNS / static hostnames" page add:

```
ems.event.kojc.ph   -> 192.168.10.10
scan.event.kojc.ph  -> 192.168.10.10
```

## 4. HTTPS certificate (important)

Phone browsers only allow the camera and offline app on **HTTPS**. Recommended:

1. Own a real domain (e.g. `kojc.ph`). Before the event, while you still have internet, obtain a Let's Encrypt
   certificate for `ems.event.kojc.ph` and `scan.event.kojc.ph` using the **DNS-01 challenge**
   (e.g. `certbot certonly --manual --preferred-challenges dns -d ems.event.kojc.ph -d scan.event.kojc.ph`).
   DNS-01 does not need the PCs to be reachable from the internet.
2. Copy `fullchain.pem` and `privkey.pem` into `deploy/onsite/certs/` on both PCs.
3. Certificates last 90 days — renew within 60 days of the event.

Alternative: your own certificate authority (e.g. `mkcert`) — then you must install the CA on **every** phone.
For a quick lab test only: `./scripts/make-test-cert.sh` (browsers will warn; cameras may refuse).

## 5. Start the main PC

```bash
docker compose build          # first time: ~5–10 minutes
docker compose up -d
docker compose ps             # everything "running"
docker compose exec app php artisan ems:keys:generate walkin
docker compose exec app php artisan ems:keys:generate bundle
```

The `keys/` folder now holds the walk-in and bundle private keys. **Copy `keys/` to the backup PC** (USB stick).
Never put the cloud's *ticket* key on these PCs — the command refuses to create one here.

Do **not** run database seeders here: staff accounts, the event and tickets come from the cloud (step 7).

## 6. Start the backup PC (replica)

```bash
docker compose --profile replica up -d
./scripts/setup-replica.sh      # copies the main DB and starts replication
./scripts/status.sh             # Replica_IO_Running: Yes, Replica_SQL_Running: Yes
```

## 7. Load the event from the cloud (after registration closes)

With internet (e.g. the day before):

```bash
docker compose exec app php artisan ems:sync pull <event-slug>
```

Without internet: on the cloud admin open **Sync → Download** for the event, bring the encrypted `.kems` file on a USB stick,
then on the main PC: **Sync → Import bundle** in the admin (or `php artisan ems:sync import <file>`).

## 8. Enroll the phones

Admin → event → **Devices → Create pairing code** (choose the gate). On each phone open
`https://scan.event.kojc.ph`, "Add to Home screen", then type the pairing code. The phone downloads all tickets
(about 75–100k records, a few seconds over Wi-Fi). Enroll phones **against the on-site server** — a phone enrolled
on the cloud trusts the cloud's configuration key and must be re-enrolled on site.

## 9. After the event

```bash
docker compose exec app php artisan ems:sync push <event-slug>   # when internet is available
```
Or download a bundle in **Sync** and import it on the cloud. Run `./scripts/backup.sh` before shutting down.

## Failover (main PC dies)

See `docs/event-day-runbook.md`. In short: on the backup PC run `./scripts/promote-replica.sh`, then either move the
two DNS names to the backup PC's IP in the router, or switch each phone to the backup server
(scanner **Settings → Use backup server**). Scanning never stops in the meantime — phones validate offline and keep
their queue until a server acknowledges it.

## Useful commands

| Task | Command |
|---|---|
| Status | `./scripts/status.sh` |
| Logs | `docker compose logs -f app horizon` |
| Backup now | `./scripts/backup.sh` |
| Recount seat groups | `docker compose exec app php artisan ems:maintain reconcile-capacity` |
| Rebuild "who is inside" | `docker compose exec app php artisan ems:maintain rebuild-admissions <event>` |
| Stop everything (data kept) | `docker compose down` |
