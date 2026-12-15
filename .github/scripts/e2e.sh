#!/usr/bin/env bash
# Test end-to-end Playwright (e2e/) sull'immagine app: avvia MariaDB (schema da initdb/,
# stessa immagine del compose) + app con le restrizioni del compose di produzione, inserisce
# i dati di prova che initdb non ha (destinazione urbanistica, foglio → zona) ed esegue i
# test in Chromium. Complementare a smoke-test.sh (HTTP con curl): qui girano JavaScript e
# form veri (upload a pezzi, calcolatore). Usato da test.yml (Docker Build Test).
#
# Uso: .github/scripts/e2e.sh <immagine-app>
# Richiede: docker, e2e/node_modules (npm ci --prefix e2e) e Chromium di Playwright.
set -euo pipefail

IMAGE="${1:?uso: e2e.sh <immagine-app>}"
DB_IMAGE="$(tr -d '\r' < docker-compose.yml | sed -n 's/^\s*image:\s*\(mariadb:.*\)$/\1/p' | sed -n 1p)"
NET="e2e-$$"
PORT="${E2E_PORT:-18090}"
BASE="http://localhost:${PORT}"
ADMIN_PASS=e2e-admin-pass

cleanup() {
  docker logs e2e-app > e2e-app.log 2>&1 || true
  docker rm -f e2e-app e2e-db >/dev/null 2>&1 || true
  docker network rm "$NET" >/dev/null 2>&1 || true
}
trap cleanup EXIT

docker network create "$NET" >/dev/null
docker run -d --name e2e-db --network "$NET" --network-alias db \
  -e MARIADB_ROOT_PASSWORD=e2e-root -e MARIADB_DATABASE=valori_venali \
  -e MARIADB_USER=vvenali -e MARIADB_PASSWORD=e2e-pass \
  -v "$PWD/initdb:/docker-entrypoint-initdb.d:ro" \
  --health-cmd "healthcheck.sh --connect --innodb_initialized" \
  --health-interval 5s --health-retries 30 \
  "$DB_IMAGE" >/dev/null

echo "Attendo MariaDB ($DB_IMAGE)..."
for _ in $(seq 1 60); do
  [ "$(docker inspect -f '{{.State.Health.Status}}' e2e-db)" = healthy ] && break
  sleep 2
done
[ "$(docker inspect -f '{{.State.Health.Status}}' e2e-db)" = healthy ] || { docker logs e2e-db; exit 1; }

docker exec e2e-db mariadb -uroot -pe2e-root valori_venali -e "
  INSERT INTO omi_destinazione_urbanistica (destinazione, coefficiente_destinazione, Cod_Tip, Stato, Valore)
    VALUES ('E2E-B1', 0.5, '20', 'NORMALE', 2);
  INSERT INTO fogli_zone_omi (foglio_catastale, zona_omi) VALUES ('1', 'B1');"

APP_PORT_IN="$(docker inspect -f '{{range $p, $_ := .Config.ExposedPorts}}{{$p}} {{end}}' "$IMAGE" | grep -oE '[0-9]+' | sort -n | tail -1)"
docker run -d --name e2e-app --network "$NET" -p "${PORT}:${APP_PORT_IN}" \
  --security-opt no-new-privileges:true --cap-drop ALL --read-only \
  --sysctl net.ipv4.ip_unprivileged_port_start=0 \
  --tmpfs /tmp --tmpfs /var/run/apache2 --tmpfs /var/lock/apache2 \
  --mount type=volume,dst=/var/www/html/uploads \
  -e DB_HOST=db -e DB_PORT=3306 \
  -e DB_NAME=valori_venali -e DB_USER=vvenali -e DB_PASS=e2e-pass \
  -e APP_URL="$BASE" \
  -e APP_SECRET=e2e-test-secret-0123456789abcdef012345 \
  -e APP_ADMIN_USER=admin -e APP_ADMIN_PASS="$ADMIN_PASS" \
  -e COMUNE_NOME="Comune di Test" -e COMUNE_PROVINCIA=XX \
  -e PEEP_ENABLED=true \
  "$IMAGE" >/dev/null

for _ in $(seq 1 30); do
  curl -fs -o /dev/null "$BASE/index.php" && break
  sleep 1
done

status=0
(cd e2e && BASE_URL="$BASE" E2E_ADMIN_PASS="$ADMIN_PASS" npx playwright test) || status=$?

if docker logs e2e-app 2>&1 | grep -E "PHP (Fatal|Parse|Warning|Deprecated)"; then
  echo "FAIL errori PHP nei log"; status=1
fi
exit "$status"
