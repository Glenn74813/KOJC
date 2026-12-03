#!/usr/bin/env bash
# Connects the KOJC EMS dev stack on this PC (Laravel on :8100, `make up`) to the Cloudflare gateway Worker:
#   1. checks Laravel answers on :8100 and builds the admin assets (Cloudflare visitors never get the Vite dev server),
#   2. opens a Cloudflare quick tunnel (https://<random>.trycloudflare.com) to it,
#   3. stores the tunnel address and the gateway key in the Worker's secrets (needs `wrangler login`).
# Same database and data as http://localhost:8100. A quick tunnel gets a new address every time it starts, so re-run
# this after a restart; the *.pages.dev addresses never change. Stop with ./stop-demo.sh.
set -Eeuo pipefail

CF_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd "$CF_DIR/.." && pwd)"
STATE="${EMS_DEMO_STATE_DIR:-$ROOT_DIR/.local/cloudflare-demo}"   # git-ignored; Laravel reads gateway-key from here
PORT="${DEMO_PORT:-8100}"
WRANGLER="$CF_DIR/node_modules/.bin/wrangler"
DC=(docker compose -f "$ROOT_DIR/deploy/dev/docker-compose.yml")

log() { printf '[demo] %s\n' "$*" >&2; }
die() { log "$*"; exit 1; }
name_of() { sed -nE 's/^name *= *"([^"]+)".*/\1/p' "$CF_DIR/$1/wrangler.toml"; }

command -v cloudflared >/dev/null || die "cloudflared not found"
[[ -x "$WRANGLER" ]] || die "wrangler not found: run ./deploy.sh first"
mkdir -p "$STATE"; chmod 700 "$STATE"
if [[ ! -s "$STATE/gateway-key" ]]; then (umask 077; openssl rand -hex 32 > "$STATE/gateway-key"); fi
chmod 644 "$STATE/gateway-key"   # read by the app container (same user); the directory itself stays 700
GATEWAY_KEY="$(tr -d '\n' < "$STATE/gateway-key")"

# ---------------------------------------------------------------- Laravel (:8100)
code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 "http://localhost:$PORT/login" || true)"
[[ "$code" == 200 ]] || die "Laravel does not answer on http://localhost:$PORT (got '$code'). Start the dev stack: make up"
log "building the admin assets"
"${DC[@]}" exec -T app npm run build >/dev/null || die "npm run build failed"

# ---------------------------------------------------------------- quick tunnel
running() { [[ -s "$STATE/$1.pid" ]] && kill -0 "$(cat "$STATE/$1.pid")" 2>/dev/null; }
if running tunnel && [[ -s "$STATE/tunnel.url" ]]; then
  TUNNEL_URL="$(cat "$STATE/tunnel.url")"
  log "tunnel already running: $TUNNEL_URL"
else
  # Cloudflare sometimes refuses new quick tunnels for a while (HTTP 429): retry with growing pauses.
  TUNNEL_URL=""
  for attempt in 1 2 3 4 5 6; do
    : > "$STATE/tunnel.log"; rm -f "$STATE/tunnel.url"
    setsid cloudflared tunnel --no-autoupdate --url "http://localhost:$PORT" > "$STATE/tunnel.log" 2>&1 < /dev/null &
    echo $! > "$STATE/tunnel.pid"
    for _ in $(seq 1 60); do
      TUNNEL_URL="$(grep -oE 'https://[a-z0-9-]+\.trycloudflare\.com' "$STATE/tunnel.log" | head -n1 || true)"
      [[ -n "$TUNNEL_URL" ]] && break
      running tunnel || break
      sleep 1
    done
    [[ -n "$TUNNEL_URL" ]] && break
    if grep -q 'status 429' "$STATE/tunnel.log" && [[ $attempt -lt 6 ]]; then
      log "Cloudflare is busy (429); trying again in $((attempt * 20)) seconds (attempt $attempt of 6)"
      sleep $((attempt * 20))
      continue
    fi
    break
  done
  [[ -n "$TUNNEL_URL" ]] || { tail -n 20 "$STATE/tunnel.log" >&2; die "the quick tunnel did not start"; }
  echo "$TUNNEL_URL" > "$STATE/tunnel.url"
  log "tunnel: $TUNNEL_URL"
fi

# ---------------------------------------------------------------- point the Worker at the tunnel
put_secret() {
  printf '%s' "$2" | (cd "$CF_DIR" && "$WRANGLER" secret put "$1" --config gateway/wrangler.jsonc) >>"$STATE/wrangler-secret.log" 2>&1
}
: > "$STATE/wrangler-secret.log"
if put_secret GATEWAY_KEY "$GATEWAY_KEY" && put_secret BACKEND_ORIGIN "$TUNNEL_URL"; then
  log "gateway Worker now forwards to the tunnel"
else
  tail -n 15 "$STATE/wrangler-secret.log" >&2
  die "could not update the Worker (run ./deploy.sh first, after 'wrangler login'), then re-run this script"
fi

cat >&2 <<MSG

  Admin:     https://kojc-demo.avtechsolutionsph.tech   (passcode: any user name, password in $STATE/site-passcode;
             then sign in with a demo account as usual)
  Public:    https://kojc-registration.avtechsolutionsph.tech   (events and registration, no passcode)
  Scanner:   https://kojc-scanner.avtechsolutionsph.tech   (enroll with a pairing code; server URL = this address)
  (also https://$(name_of admin).pages.dev, https://$(name_of registration).pages.dev, https://$(name_of scanner).pages.dev)
  Stop:      $CF_DIR/stop-demo.sh

MSG
