#!/usr/bin/env bash
# Smoke test dell'immagine app: avvia MariaDB (schema da initdb/) + app,
# verifica che home, admin login e asset self-hosted rispondano 200 e che
# nei log non ci siano errori PHP. Usato da test.yml e publish-latest.yml:
# è il gate che rende sicuro l'auto-merge Dependabot.
#
# Uso: .github/scripts/smoke-test.sh <immagine-app>
set -euo pipefail

IMAGE="${1:?uso: smoke-test.sh <immagine-app>}"
# tr -d '\r': checkout Windows con autocrlf → "invalid reference format"
DB_IMAGE="$(tr -d '\r' < docker-compose.yml | sed -n 's/^\s*image:\s*\(mariadb:.*\)$/\1/p' | sed -n 1p)"
NET="smoke-$$"
PORT=18080
BASE="http://localhost:${PORT}"

cleanup() {
  docker logs smoke-app > smoke-app.log 2>&1 || true
  docker rm -f smoke-app smoke-app-off smoke-db >/dev/null 2>&1 || true
  docker network rm "$NET" >/dev/null 2>&1 || true
}
trap cleanup EXIT

docker network create "$NET" >/dev/null

docker run -d --name smoke-db --network "$NET" --network-alias db \
  -e MARIADB_ROOT_PASSWORD=smoke-root \
  -e MARIADB_DATABASE=valori_venali \
  -e MARIADB_USER=vvenali \
  -e MARIADB_PASSWORD=smoke-pass \
  -v "$PWD/initdb:/docker-entrypoint-initdb.d:ro" \
  --security-opt no-new-privileges:true --cap-drop ALL \
  --cap-add CHOWN --cap-add DAC_OVERRIDE --cap-add FOWNER --cap-add SETGID --cap-add SETUID \
  --read-only --tmpfs /run/mysqld --tmpfs /tmp \
  --health-cmd "healthcheck.sh --connect --innodb_initialized" \
  --health-interval 5s --health-retries 30 \
  "$DB_IMAGE" >/dev/null

echo "Attendo MariaDB ($DB_IMAGE)..."
for _ in $(seq 1 60); do
  [ "$(docker inspect -f '{{.State.Health.Status}}' smoke-db)" = healthy ] && break
  sleep 2
done
[ "$(docker inspect -f '{{.State.Health.Status}}' smoke-db)" = healthy ] || { docker logs smoke-db; exit 1; }

# Porta e utente dall'immagine (fino a v2.4.x root, poi www-data; porta 80).
# Le immagini non-root girano con le stesse restrizioni del compose di produzione.
APP_PORT_IN="$(docker inspect -f '{{range $p, $_ := .Config.ExposedPorts}}{{$p}} {{end}}' "$IMAGE" | grep -oE '[0-9]+' | sort -n | tail -1)"
APP_USER="$(docker inspect -f '{{.Config.User}}' "$IMAGE")"
HARDEN=()
if [ -n "$APP_USER" ]; then
  HARDEN=(--security-opt no-new-privileges:true --cap-drop ALL --read-only
    --sysctl net.ipv4.ip_unprivileged_port_start=0
    --tmpfs /tmp --tmpfs /var/run/apache2 --tmpfs /var/lock/apache2
    --mount type=volume,dst=/var/www/html/uploads)
fi
echo "App: utente '${APP_USER:-root}', porta $APP_PORT_IN"

docker run -d --name smoke-app --network "$NET" -p "${PORT}:${APP_PORT_IN}" \
  "${HARDEN[@]}" \
  -e DB_HOST=db -e DB_PORT=3306 \
  -e DB_NAME=valori_venali -e DB_USER=vvenali -e DB_PASS=smoke-pass \
  -e APP_URL="$BASE" \
  -e APP_SECRET=smoke-test-secret-0123456789abcdef0123 \
  -e APP_ADMIN_USER=admin -e APP_ADMIN_PASS=smoke-admin-pass \
  -e COMUNE_NOME="Comune di Test" -e COMUNE_PROVINCIA=XX \
  -e PEEP_ENABLED=true \
  "$IMAGE" >/dev/null

for _ in $(seq 1 30); do
  curl -fs -o /dev/null "$BASE/index.php" && break
  sleep 1
done

fail=0
check() {
  local path="$1" code
  code="$(curl -s -o /dev/null -w '%{http_code}' "$BASE$path")"
  if [ "$code" = 200 ]; then echo "OK   $code $path"; else echo "FAIL $code $path"; fail=1; fi
}

check /index.php
check /admin/login.php

# Il 200 non basta: con display_errors un Fatal (es. tabella mancante) esce nella
# pagina con 200 e non nei log. Le pagine PHP devono essere pulite e il form di
# login deve avere il token CSRF (sessione scrivibile + DB raggiungibile).
for path in /index.php /admin/login.php; do
  body="$(curl -s "$BASE$path")"
  if grep -qE '(Fatal|Parse) error|Warning</b>|Errore di connessione al database' <<<"$body"; then
    echo "FAIL errore PHP/DB nella pagina $path"; fail=1
  fi
done
if grep -q 'name="csrf_token" value="[0-9a-f]\{64\}"' <<<"$(curl -s "$BASE/admin/login.php")"; then
  echo "OK   token CSRF nel form di login"
else
  echo "FAIL token CSRF assente nel form di login"; fail=1
fi
# Asset self-hosted: solo se la sorgente li prevede (i tag vecchi usano il CDN)
if [ -f package.json ]; then
  check /assets/bootstrap-italia/css/bootstrap-italia.min.css
  check /assets/bootstrap-italia/js/bootstrap-italia.bundle.min.js
  # Il nome dei file font cambia tra versioni: lo ricavo da loadFonts() nel bundle.
  # sed -n 1p e non head -1: head chiude la pipe, grep prende SIGPIPE e con
  # pipefail lo script esce (141) a seconda dei tempi.
  FONT="$(curl -s "$BASE/assets/bootstrap-italia/js/bootstrap-italia.bundle.min.js" \
    | grep -o 'Titillium_Web/[A-Za-z0-9_.-]*\.woff2' | sed -n 1p)"
  if [ -n "$FONT" ]; then check "/assets/bootstrap-italia/fonts/$FONT"; else echo "FAIL font non trovato nel bundle"; fail=1; fi
fi

if [ -n "$APP_USER" ]; then
  # Filesystem in sola lettura: il codice non è scrivibile, uploads/ sì
  if docker exec smoke-app sh -c 'touch /var/www/html/index.php' 2>/dev/null; then
    echo "FAIL codice scrivibile dal processo web"; fail=1
  else
    echo "OK   codice in sola lettura"
  fi
  # Un .php in uploads/ non viene mai eseguito né servito
  docker exec smoke-app sh -c 'echo "<?php echo \"ESEGUITO\";" > /var/www/html/uploads/smoke.php'
  code="$(curl -s -o smoke-upload.out -w '%{http_code}' "$BASE/uploads/smoke.php")"
  if [ "$code" = 403 ] && ! grep -q ESEGUITO smoke-upload.out; then
    echo "OK   $code /uploads/smoke.php (PHP bloccato)"
  else
    echo "FAIL $code /uploads/smoke.php (PHP eseguibile in uploads)"; fail=1
  fi
  rm -f smoke-upload.out
fi

# Modulo PEEP (api_peep.php): solo se l'immagine lo contiene. I rebuild di
# :latest da un tag precedente al modulo girano con questo script.
if docker exec smoke-app test -f /var/www/html/api_peep.php; then
  expect() {
    local want="$1" path="$2" needle="${3:-}" code
    code="$(curl -s -o smoke-peep.out -w '%{http_code}' "$BASE$path")"
    if [ "$code" = "$want" ] && { [ -z "$needle" ] || grep -qF -- "$needle" smoke-peep.out; }; then
      echo "OK   $code $path"
    else
      echo "FAIL $code $path (atteso $want${needle:+ con '$needle'})"; fail=1
    fi
  }
  expect 200 '/api_peep.php?action=fogli' '[]'
  expect 404 '/api_peep.php?action=calcolo&foglio=abc&particella=' 'Edificio non trovato'
  expect 404 '/api_peep.php?action=calcolo&id_edificio=-1' 'Edificio non trovato'
  expect 400 '/api_peep.php?action=xyz' 'Azione non valida'
  expect 200 '/api_omi.php?foglio=1&destinazione=B1' '{'
  # Calcolo completo su un edificio di prova (tabelle create dalla prima chiamata)
  docker exec smoke-db mariadb -uroot -psmoke-root valori_venali -e "
    INSERT INTO peep_comparti (id_comparto, descrizione, data_convenzione, corrispettivo, durata, riscatto)
      VALUES (1, 'SMOKE', '1994-12-06', 3314.15, 99, 1);
    INSERT INTO peep_edifici (id_edificio, id_comparto, denominazione, foglio, particella, superficie_area)
      VALUES (1, 1, 'SMOKE', 8, 998, 1360);" >/dev/null || { echo "FAIL insert edificio di prova"; fail=1; }
  expect 200 '/api_peep.php?action=particelle&foglio=8' '"value":"998"'
  expect 200 '/api_peep.php?action=calcolo&foglio=8&particella=998' '"k_affrancazione"'
  rm -f smoke-peep.out
else
  echo "SKIP api_peep.php assente (immagine precedente al modulo PEEP)"
fi

# Admin PEEP (fase 2): solo se l'immagine contiene le pagine
if docker exec smoke-app test -f /var/www/html/admin/peep_edifici.php; then
  jar=smoke-cookies.txt
  token="$(curl -s -c "$jar" "$BASE/admin/login.php" \
    | grep -o 'name="csrf_token" value="[0-9a-f]*"' | head -1 | sed 's/.*value="//;s/"$//')" || true
  [ -n "$token" ] || { echo "FAIL token CSRF assente nella pagina di login"; fail=1; }
  code="$(curl -s -o /dev/null -w '%{http_code}' -b "$jar" -c "$jar" \
    --data-urlencode "csrf_token=$token" --data-urlencode username=admin \
    --data-urlencode password=smoke-admin-pass "$BASE/admin/login.php")"
  [ "$code" = 302 ] && echo "OK   login admin" || { echo "FAIL login admin ($code)"; fail=1; }
  for path in /admin/dashboard.php /admin/peep_edifici.php /admin/peep_comparti.php \
              /admin/peep_istat.php '/admin/peep_edifici.php?id=1' /admin/impostazioni.php; do
    code="$(curl -s -o smoke-admin.out -w '%{http_code}' -b "$jar" "$BASE$path")"
    # 200 + niente errori PHP + pagina admin vera (non il form di login dopo un redirect)
    if [ "$code" = 200 ] && ! grep -qE '(Fatal|Parse) error|Warning</b>|Deprecated</b>' smoke-admin.out \
       && grep -q 'logout.php' smoke-admin.out; then
      echo "OK   $code $path"
    else
      echo "FAIL $code $path"; fail=1
    fi
  done
  if grep -q 'segnalazioni' <<<"$(curl -s -b "$jar" "$BASE/admin/peep_edifici.php")"; then
    echo "OK   pannello controlli in PEEP → Edifici"
  else
    echo "FAIL pannello controlli PEEP assente"; fail=1
  fi
  # Salvataggio vero di un comparto con testo accentato: esercita la validazione
  # sull'immagine (php:8.6-apache senza mbstring dava 500 solo qui)
  # initdb non carica destinazioni: ne crea una per la zona PRG del comparto
  zona="$(docker exec smoke-db mariadb -uroot -psmoke-root valori_venali -N -e "
    INSERT INTO omi_destinazione_urbanistica (destinazione, coefficiente_destinazione, Cod_Tip, Stato, Valore)
      VALUES ('SMOKE-ZONA', 0.45, '21', 'NORMALE', 2);
    SELECT LAST_INSERT_ID();")" || true
  code="$(curl -s -o smoke-admin.out -w '%{http_code}' -b "$jar" \
    --data-urlencode "csrf_token=$token" --data 'costruttore=Societ%C3%A0%20di%20prova' \
    --data 'descrizione=Smoke&ubicazione=&lotto=&data_convenzione=1985-03-04&durata=99&riscatto=1' \
    --data 'corrispettivo=1000&superficie=100&notaio=&repertorio=&raccolta=' \
    --data-urlencode "id_destinazione=$zona" \
    "$BASE/admin/peep_comparti.php")"
  if [ "$code" = 302 ]; then
    echo "OK   302 salvataggio comparto (POST /admin/peep_comparti.php)"
  else
    echo "FAIL $code salvataggio comparto"; grep -o 'alert-danger[^<]*<[^<]*' smoke-admin.out | head -3; fail=1
  fi
  # Zona PRG del comparto (v3.3.0): solo se l'immagine ha la colonna
  if docker exec smoke-app grep -q id_destinazione /var/www/html/includes/peep_db.php; then
    salvata="$(docker exec smoke-db mariadb -uroot -psmoke-root valori_venali -N -e \
      "SELECT id_destinazione FROM peep_comparti ORDER BY id_comparto DESC LIMIT 1")" || true
    if [ -n "$zona" ] && [ "$salvata" = "$zona" ]; then
      echo "OK   zona PRG del comparto salvata"
    else
      echo "FAIL zona PRG del comparto (attesa '$zona', salvata '$salvata')"; fail=1
    fi
  fi
  rm -f "$jar" smoke-admin.out
else
  echo "SKIP admin PEEP assente (immagine precedente alla fase 2)"
fi

# Upload a pezzi (proxy di produzione limitato a 1 MB): pezzo ricevuto e script servito
if docker exec smoke-app test -f /var/www/html/admin/upload_chunk.php; then
  jar=smoke-cookies.txt
  token="$(curl -s -c "$jar" "$BASE/admin/login.php" \
    | grep -o 'name="csrf_token" value="[0-9a-f]*"' | head -1 | sed 's/.*value="//;s/"$//')" || true
  curl -s -o /dev/null -b "$jar" -c "$jar" --data-urlencode "csrf_token=$token" \
    --data-urlencode username=admin --data-urlencode password=smoke-admin-pass "$BASE/admin/login.php"
  printf 'pezzo di prova\n' > smoke-chunk.txt
  code="$(curl -s -o smoke-chunk.out -w '%{http_code}' -b "$jar" -F "csrf_token=$token" \
    -F upload_id=0123456789abcdef0123456789abcdef -F indice=0 -F totale=1 \
    -F chunk=@smoke-chunk.txt "$BASE/admin/upload_chunk.php")"
  if [ "$code" = 200 ] && grep -q '"errore":null' smoke-chunk.out; then
    echo "OK   200 /admin/upload_chunk.php"
  else
    echo "FAIL $code /admin/upload_chunk.php"; fail=1
  fi
  check /js/upload-chunk.js
  rm -f "$jar" smoke-chunk.txt smoke-chunk.out
fi

# Modulo PEEP spento (default per gli altri Comuni): API e pagine rispondono 404
if docker exec smoke-app test -f /var/www/html/admin/peep_init.php; then
  PORT_OFF=$((PORT + 1))
  docker run -d --name smoke-app-off --network "$NET" -p "${PORT_OFF}:${APP_PORT_IN}" \
    "${HARDEN[@]}" \
    -e DB_HOST=db -e DB_PORT=3306 \
    -e DB_NAME=valori_venali -e DB_USER=vvenali -e DB_PASS=smoke-pass \
    -e APP_URL="http://localhost:${PORT_OFF}" \
    -e APP_SECRET=smoke-test-secret-0123456789abcdef0123 \
    -e APP_ADMIN_USER=admin -e APP_ADMIN_PASS=smoke-admin-pass \
    -e COMUNE_NOME="Comune di Test" -e COMUNE_PROVINCIA=XX \
    "$IMAGE" >/dev/null
  for _ in $(seq 1 30); do
    curl -fs -o /dev/null "http://localhost:${PORT_OFF}/index.php" && break
    sleep 1
  done
  jar=smoke-cookies-off.txt
  token="$(curl -s -c "$jar" "http://localhost:${PORT_OFF}/admin/login.php" \
    | grep -o 'name="csrf_token" value="[0-9a-f]*"' | head -1 | sed 's/.*value="//;s/"$//')" || true
  curl -s -o /dev/null -b "$jar" -c "$jar" --data-urlencode "csrf_token=$token" \
    --data-urlencode username=admin --data-urlencode password=smoke-admin-pass \
    "http://localhost:${PORT_OFF}/admin/login.php"
  for path in "/api_peep.php?action=fogli" /admin/peep_edifici.php; do
    code="$(curl -s -o /dev/null -w '%{http_code}' -b "$jar" "http://localhost:${PORT_OFF}${path}")"
    if [ "$code" = 404 ]; then
      echo "OK   404 ${path} (modulo spento)"
    else
      echo "FAIL ${code} ${path} con modulo spento (atteso 404)"; fail=1
    fi
  done
  docker logs smoke-app-off >> smoke-app.log 2>&1 || true
  docker rm -f smoke-app-off >/dev/null 2>&1 || true
  rm -f "$jar"
fi

if docker logs smoke-app 2>&1 | grep -E "PHP (Fatal|Parse|Warning|Deprecated)"; then
  echo "FAIL errori PHP nei log"; fail=1
fi

exit "$fail"
