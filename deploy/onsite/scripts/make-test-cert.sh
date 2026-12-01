#!/bin/bash
# Creates a self-signed certificate for testing ONLY (phones will warn and the
# camera may refuse). For the real event use a trusted certificate — see README.
set -e
cd "$(dirname "$0")/.."
source .env
mkdir -p certs
openssl req -x509 -newkey rsa:2048 -nodes -days 30 \
  -keyout certs/privkey.pem -out certs/fullchain.pem \
  -subj "/CN=${EMS_HOST}" -addext "subjectAltName=DNS:${EMS_HOST},DNS:${SCAN_HOST},DNS:localhost"
echo "Wrote certs/fullchain.pem and certs/privkey.pem"
