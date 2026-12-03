#!/usr/bin/env bash
# Live, non-destructive security checks of the online demo (docs/security-review-2026-12-03.md).
# Nothing is created: every registration attempt is designed to be refused. Usage: tools/vapt/live-check.sh
set -uo pipefail
A=${ADMIN:-https://kojc-demo.avtechsolutionsph.tech}
R=${REG:-https://kojc-registration.avtechsolutionsph.tech}
S=${SCAN:-https://kojc-scanner.avtechsolutionsph.tech}
EVENT=${EVENT:-$(curl -s "$R/" | grep -oE '&quot;slug&quot;:&quot;[a-z0-9-]+|"slug":"[a-z0-9-]+' | head -1 | grep -oE '[a-z0-9-]+$')}
[ -n "$EVENT" ] || { echo "No open event found on $R (set EVENT=<slug>)" >&2; exit 2; }
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
JAR=$(mktemp); trap 'rm -f "$JAR"' EXIT
c(){ curl -s -o /dev/null --path-as-is -w "%{http_code}" --max-time 20 "$@"; }
fails=0
chk(){ if [ "$2" = "$3" ]; then echo "ok    $1"; else echo "FAIL  $1 (got $2, want $3)"; fails=$((fails+1)); fi; }
yes(){ if eval "$2"; then echo "ok    $1"; else echo "FAIL  $1"; fails=$((fails+1)); fi; }

echo "== admin passcode"
for p in /login /dashboard /horizon /config/users /LOGIN //login /e/%2e%2e/login /build/../login /api/device/v1/config; do chk "401 $p" "$(c "$A$p")" 401; done
echo "== registration site sends staff pages to the admin site"
for p in /login /dashboard /e/%2e%2e/dashboard /t/../login; do chk "302 $p" "$(c "$R$p")" 302; done
yes "no open redirect" '[[ "$(curl -s -o /dev/null -w "%{redirect_url}" "$R//evil.example/x")" == "$A/"* ]]'
echo "== transport"
for h in "$A" "$R" "$S"; do chk "http→https ${h#https://}" "$(c "${h/https/http}/")" 301; done
yes "HSTS on registration" 'curl -s -D - -o /dev/null "$R/" | grep -qi "^strict-transport-security"'
yes "no X-Powered-By" '! curl -s -D - -o /dev/null "$R/" | grep -qi "^x-powered-by"'
echo "== backend"
TUNNEL=$(cat "$ROOT/.local/cloudflare-demo/tunnel.url" 2>/dev/null || true)
[ -n "$TUNNEL" ] && chk "tunnel bypass refused" "$(c "$TUNNEL/login")" 403
chk "device API fake token" "$(c -H 'Authorization: Bearer x.y' "$S/api/device/v1/config")" 401
chk "enroll malformed key" "$(c -X POST -H 'Accept: application/json' -H 'Content-Type: application/json' -d '{"code":"AAAA-BBBB-CCCC","device_uuid":"00000000-0000-4000-8000-000000000000","public_key":["x"]}' "$S/api/device/v1/enroll")" 422
yes "CORS closed to other sites" '! curl -s -D - -o /dev/null -H "Origin: https://evil.example" "$S/api/device/v1/config" | grep -qi "access-control-allow-origin"'
yes "no stack traces" '! curl -s -X POST -H "Accept: application/json" "$S/api/sync/v1/events/x/import" | grep -q "/repo/"'
echo "== public forms (event: $EVENT)"
curl -s -c "$JAR" -b "$JAR" -o /dev/null "$R/e/$EVENT"
X=$(python3 -c "import sys,urllib.parse;[print(urllib.parse.unquote(l.split()[-1])) for l in open(sys.argv[1]) if 'XSRF-TOKEN' in l]" "$JAR")
post(){ curl -s -c "$JAR" -b "$JAR" -o /dev/null -w "%{http_code}" --max-time 20 -X POST -H 'Accept: application/json' -H 'Content-Type: application/json' -H "X-XSRF-TOKEN: $X" -d "$1" "$2"; }
chk "phone as object refused" "$(post '{"leader":{"phone":{"x":1}}}' "$R/e/$EVENT")" 422
chk "no human check refused" "$(post '{"leader":{"first_name":"V","last_name":"P","phone":"09170000999"},"consent":true}' "$R/e/$EVENT")" 422
chk "resend contact as list refused" "$(post '{"contact":["a"]}' "$R/e/$EVENT/resend")" 422
chk "no CSRF token refused" "$(c -X POST -H 'Accept: application/json' -H 'Content-Type: application/json' -d '{}' "$R/e/$EVENT")" 419
chk "bad link signature refused" "$(c "$R/e/$EVENT/done/XXXXXXXX?signature=x")" 403
echo "failures: $fails"; exit $((fails > 0))
