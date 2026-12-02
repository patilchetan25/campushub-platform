#!/usr/bin/env bash
# Creates a self-signed certificate for https://localhost (development only). Safe to re-run.
set -euo pipefail
cd "$(dirname "$0")/.."

mkdir -p nginx/certs
docker run --rm -v "$PWD/nginx/certs":/certs alpine/openssl \
  req -x509 -newkey rsa:2048 -nodes -days 825 \
  -keyout /certs/localhost.key -out /certs/localhost.crt \
  -subj "/CN=localhost" \
  -addext "subjectAltName=DNS:localhost,IP:127.0.0.1"
chmod 600 nginx/certs/localhost.key
echo "Created infra/nginx/certs/localhost.crt (+ private key, never commit it)"
