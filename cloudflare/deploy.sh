#!/usr/bin/env bash
# Publishes the KOJC EMS online demo to Cloudflare: the gateway Worker, the admin, registration and scanner sites.
#   ./deploy.sh               all four
#   ./deploy.sh gateway       the Worker only
#   ./deploy.sh admin         the admin site only (its pages come from Laravel; this only updates the passcode/routing)
#   ./deploy.sh registration  the public registration site only (routing)
#   ./deploy.sh scanner    the scanner site only (after scanner changes: rebuilds the PWA)
# Needs `wrangler login` once (cloudflare/node_modules/.bin/wrangler login). Creates the Pages projects on first use
# and stores the admin passcode (.local/cloudflare-demo/site-passcode) as the admin site's DEMO_PASSCODE secret.
set -Eeuo pipefail

CF_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd "$CF_DIR/.." && pwd)"
STATE="${EMS_DEMO_STATE_DIR:-$ROOT_DIR/.local/cloudflare-demo}"
WRANGLER="$CF_DIR/node_modules/.bin/wrangler"
DC=(docker compose -f "$ROOT_DIR/deploy/dev/docker-compose.yml")
WHAT="${1:-all}"

log() { printf '[deploy] %s\n' "$*" >&2; }
name_of() { sed -nE 's/^name *= *"([^"]+)".*/\1/p' "$CF_DIR/$1/wrangler.toml"; }
[[ -x "$WRANGLER" ]] || { log "installing wrangler (cloudflare/node_modules)"; (cd "$CF_DIR" && npm install --no-audit --no-fund); }
mkdir -p "$STATE"; chmod 700 "$STATE"

ensure_project() {
  local project="$1"
  if ! "$WRANGLER" pages project list 2>/dev/null | grep -qE "[│|] *$project *[│|]"; then
    log "creating the Pages project $project"
    "$WRANGLER" pages project create "$project" --production-branch main
  fi
}

if [[ "$WHAT" == all || "$WHAT" == gateway ]]; then
  log "deploying the gateway Worker"
  (cd "$CF_DIR" && "$WRANGLER" deploy --config gateway/wrangler.jsonc)
fi

if [[ "$WHAT" == all || "$WHAT" == admin ]]; then
  project="$(name_of admin)"
  cd "$CF_DIR/admin"
  ensure_project "$project"
  if [[ ! -s "$STATE/site-passcode" ]]; then
    (umask 077; printf 'kojc-%s' "$(openssl rand -hex 5)" > "$STATE/site-passcode")
  fi
  log "setting the admin passcode"
  tr -d '\n' < "$STATE/site-passcode" | "$WRANGLER" pages secret put DEMO_PASSCODE --project-name "$project" >/dev/null
  log "deploying the admin site"
  "$WRANGLER" pages deploy --branch main --commit-dirty=true
fi

if [[ "$WHAT" == all || "$WHAT" == registration ]]; then
  project="$(name_of registration)"
  cd "$CF_DIR/registration"
  ensure_project "$project"
  log "deploying the registration site"
  "$WRANGLER" pages deploy --branch main --commit-dirty=true
fi

if [[ "$WHAT" == all || "$WHAT" == scanner ]]; then
  project="$(name_of scanner)"
  log "building the scanner PWA"
  "${DC[@]}" exec -T -w /repo/scanner app npm run build >/dev/null
  rm -rf "$CF_DIR/scanner/dist"
  cp -r "$ROOT_DIR/scanner/dist" "$CF_DIR/scanner/dist"
  cp "$CF_DIR/scanner/static/_headers" "$CF_DIR/scanner/dist/_headers"
  cd "$CF_DIR/scanner"
  ensure_project "$project"
  log "deploying the scanner site"
  "$WRANGLER" pages deploy --branch main --commit-dirty=true
fi
