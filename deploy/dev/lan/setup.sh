#!/bin/bash
# make lan — expose the dev system on your Wi-Fi over HTTPS for phone testing.
set -euo pipefail
cd "$(dirname "$0")/.."            # deploy/dev
DC="docker compose -f docker-compose.yml"
IP="${LAN_IP:-$(ip -4 route get 1.1.1.1 2>/dev/null | grep -oP 'src \K[\d.]+' || hostname -I | awk '{print $1}')}"

# 1) Self-signed certificate for this IP (re-made when the IP changes).
if [ ! -f lan/certs/cert.pem ] || [ "$(cat lan/certs/ip 2>/dev/null)" != "$IP" ]; then
  openssl req -x509 -newkey rsa:2048 -nodes -days 30 -keyout lan/certs/key.pem -out lan/certs/cert.pem \
    -subj "/CN=KOJC EMS dev ${IP}" -addext "subjectAltName=IP:${IP},DNS:localhost" 2>/dev/null
  echo "$IP" > lan/certs/ip
fi

# 2) Phones can't reach the Vite dev server, so serve built assets instead.
$DC stop vite >/dev/null 2>&1 || true
rm -f ../../app/public/hot
$DC run --rm --no-deps app npm run build >/dev/null
$DC run --rm --no-deps scanner npm run build >/dev/null

# 3) Start the HTTPS proxy.
$DC --profile lan up -d lan-proxy >/dev/null

cat <<MSG

  LAN testing is on. On your phone (same Wi-Fi as this computer):

    Scanner app : https://${IP}:9444
    Admin/kiosk : https://${IP}:9443

  The certificate is self-signed: tap "Advanced" -> "Proceed" once per address.
  Phone camera works after that; installing as an app / offline mode needs a
  trusted certificate (see deploy/onsite/README.md step 4).

  Stop with: make lan-stop   (restores the normal dev server)
MSG
