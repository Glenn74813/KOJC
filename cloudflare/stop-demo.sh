#!/usr/bin/env bash
# Stops the quick tunnel started by demo-backend.sh (by PID, never by name). The dev stack keeps running.
set -uo pipefail
ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
STATE="${EMS_DEMO_STATE_DIR:-$ROOT_DIR/.local/cloudflare-demo}"
f="$STATE/tunnel.pid"
if [[ -s "$f" ]]; then
  pid="$(cat "$f")"
  if kill -0 "$pid" 2>/dev/null; then
    echo "[demo] stopping the tunnel (pid $pid)"
    kill -TERM -- "-$pid" 2>/dev/null || kill -TERM "$pid" 2>/dev/null
    for _ in $(seq 1 60); do kill -0 "$pid" 2>/dev/null || break; sleep 0.5; done
    kill -0 "$pid" 2>/dev/null && kill -KILL -- "-$pid" 2>/dev/null
  fi
  rm -f "$f"
fi
rm -f "$STATE/tunnel.url"
echo "[demo] stopped; the sites show 'backend not reachable' until demo-backend.sh runs again"
