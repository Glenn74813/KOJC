# Cloudflare demo deployment (Pages + Worker + quick tunnel, no domain needed)

An online **demo** of KOJC EMS, served from the dev stack on this PC. It is not the production design: production
runs on the cloud server and the on-site servers described in `docs/architecture.md`.

```
Staff    ──► https://kojc-demo.avtechsolutionsph.tech          (Pages kojc-ems: admin, behind a passcode;
                                                                 events list and /e/* go to the registration site)
Attendee ──► https://kojc-registration.avtechsolutionsph.tech  (Pages kojc-ems-registration: events, registration,
                                                                 ticket links; staff pages go to the admin site)
Phone    ──► https://kojc-scanner.avtechsolutionsph.tech       (Pages kojc-ems-scanner: the scanner PWA, real HTTPS;
                                                                 /api/* forwarded)
               (each also answers on https://<project>.pages.dev)
               │  functions/_middleware.js → service binding
               ▼
            kojc-ems-gateway  (Worker, no public URL; adds X-EMS-Gateway-Key)
               │  BACKEND_ORIGIN = https://<random>.trycloudflare.com
               ▼
            Cloudflare quick tunnel ──► this PC: Laravel on :8100 (make up) ──► the dev MySQL database
```

**Custom domains.** In the demo's Cloudflare account (Workers & Pages → project → Custom domains → My DNS
provider) add `kojc-demo…` to `kojc-ems`, `kojc-registration…` to `kojc-ems-registration` and `kojc-scanner…` to
`kojc-ems-scanner`. Where avtechsolutionsph.tech's DNS is managed, add CNAME records (DNS only):
`kojc-demo` → `kojc-ems.pages.dev`, `kojc-registration` → `kojc-ems-registration.pages.dev`,
`kojc-scanner` → `kojc-ems-scanner.pages.dev`. The addresses each site redirects to are in the `[vars]` of
`admin/wrangler.toml` and `registration/wrangler.toml`. Add the registration addresses to the Turnstile widget.

**One database.** The sites use the same Laravel app and data as http://localhost:8100: a registration made online
shows locally and the other way round.

Everything is free (`*.pages.dev`, Workers Free plan, quick tunnels). The trade-offs:

* The sites work only while **this PC is on, the dev stack runs (`make up`) and `demo-backend.sh` has connected the
  tunnel**. When they don't, pages say the backend is unreachable and enrolled phones keep scanning offline.
* A quick tunnel gets a **new address every time it starts** (Cloudflare sometimes refuses new ones for a minute with
  `429`; the script retries by itself, waiting a little longer each time). Re-running `demo-backend.sh` updates the Worker; the `pages.dev` addresses
  never change. A permanent setup needs a domain on Cloudflare and a named tunnel.
* The demo accounts share a test password, so the **admin site needs a passcode** first (the browser asks for a user
  name and password: any user name, the passcode as password; then sign in to EMS as usual). Attendees use the
  separate registration site, which has no passcode and serves only the events list, the registration forms
  (`/e/<slug>`) and signed ticket links (`/t/...`). The scanner site has no passcode; phones need a pairing code and
  sign every request.
* The tunnel address cannot be used to go around the passcode: Laravel refuses requests that come through
  Cloudflare without the gateway's key (`App\Http\Middleware\CloudflareGateway`).
* Only use demo or synthetic data here: the sites are on the public internet.

Limits of the demo: live dashboard updates (Reverb websockets) are not forwarded, so the Live page needs a refresh;
ticket links in emails sent by the queue use `APP_URL` (localhost), so open tickets from the confirmation page or
the kiosk instead.

## One-time setup

Prerequisites: the dev stack (`make up`), `cloudflared`, Node.js on the host.

```bash
cloudflare/node_modules/.bin/wrangler login   # once (deploy.sh installs wrangler first if missing)
cloudflare/deploy.sh                          # deploys the gateway Worker and creates + deploys both Pages sites
cloudflare/demo-backend.sh                    # builds admin assets, opens the tunnel, points the Worker at it
```

The admin passcode is in `.local/cloudflare-demo/site-passcode`.

## Testing a phone scanner online

1. On https://kojc-ems.pages.dev: Configuration → Devices → create a pairing code (for an event, or "No event yet").
2. On the phone: open https://kojc-ems-scanner.pages.dev, enter the code. The server address is the site itself.
3. Wait until the phone shows its tickets, then scan. Airplane mode still scans (offline mode); scans upload later.

## Day to day

| Task | Command |
|---|---|
| Start the demo (after a reboot, or if a site says the backend is unreachable) | `cloudflare/demo-backend.sh` |
| Stop it (the tunnel only; the dev stack keeps running) | `cloudflare/stop-demo.sh` |
| Admin / Laravel changes | `cloudflare/demo-backend.sh` (rebuilds the admin assets; pages come from this PC) |
| Scanner changes | `cloudflare/deploy.sh scanner` |
| Gateway changes | `cloudflare/deploy.sh gateway` |
| Change the passcode | delete `.local/cloudflare-demo/site-passcode`, then `cloudflare/deploy.sh admin` |

State (gateway key, passcode, logs, PIDs) lives in `.local/cloudflare-demo/` (git-ignored). Laravel reads the gateway
key from there (`EMS_CLOUDFLARE_GATEWAY_KEY_FILE` to move it; set `EMS_DEMO_STATE_DIR` for the scripts too). Project
names are `name` in `admin/wrangler.toml` and `scanner/wrangler.toml`.
