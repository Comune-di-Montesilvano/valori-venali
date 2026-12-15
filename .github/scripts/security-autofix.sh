#!/usr/bin/env bash
# Correzioni autonome delle vulnerabilità con versione corretta (security-autofix.yml).
# Rete di sicurezza per quando Dependabot non apre l'alert o l'attesa di 30 giorni
# blocca la PR: eccezione voluta all'attesa, solo per vulnerabilità note. Come
# ComunicaPA #540: HIGH/CRITICAL con versioni pubblicate da MIN_AGE_HOURS (48h), le altre
# gravità da LOW_AGE_HOURS (30 giorni), anche strumenti di sviluppo. Versione ridotta.
#
#   npm      / (asset) ed e2e/ (Playwright): `npm audit fix --package-lock-only --before`,
#            prima a 30 giorni su tutto, poi a 48h se restano HIGH/CRITICAL; ogni giro
#            tenuto solo se riduce le vulnerabilità e non declassa niente.
#   composer advisory di `composer audit` → `composer update <pacchetti> -W` (solo lock),
#            48h per HIGH/CRITICAL, 30 giorni per il resto; scartato se una versione
#            cambiata è più giovane dell'attesa o se l'audit non migliora.
#   immagini php (runtime) e mariadb, solo HIGH/CRITICAL: digest più recente dello STESSO
#            tag, pubblicato da 48h, se corregge almeno una HIGH/CRITICAL con fix e non ne
#            aggiunge (Trivy sui due digest). mariadb sempre uguale in docker/db e compose.
#
# Modifica solo i file del working tree; il commit lo fa il workflow con gh-commit.mjs
# (allowlist). Riepilogo markdown in $SUMMARY_FILE, residui in $RESIDUAL_FILE.
# Variabili: FORCE=true salta le attese; MIN_AGE_HOURS (48), LOW_AGE_HOURS (720).
# Richiede: npm, composer, docker (buildx imagetools), trivy, jq.
set -euo pipefail

MIN_AGE_HOURS="${MIN_AGE_HOURS:-48}"
LOW_AGE_HOURS="${LOW_AGE_HOURS:-720}"
FORCE="${FORCE:-false}"
SUMMARY_FILE="${SUMMARY_FILE:-autofix-summary.md}"
RESIDUAL_FILE="${RESIDUAL_FILE:-autofix-residual.md}"
: > "$SUMMARY_FILE"
: > "$RESIDUAL_FILE"
limit=$(date -u -d "-${MIN_AGE_HOURS} hours" +%s)
limit_low=$(date -u -d "-${LOW_AGE_HOURS} hours" +%s)
if [[ "$FORCE" == true ]]; then limit=$(date -u +%s); limit_low=$limit; fi
before=$(date -u -d "@$limit" +%Y-%m-%dT%H:%M:%SZ)
before_low=$(date -u -d "@$limit_low" +%Y-%m-%dT%H:%M:%SZ)
say() { echo "$*" | tee -a "$SUMMARY_FILE"; }
residual() { echo "$*" | tee -a "$RESIDUAL_FILE"; }

# --- npm (asset di produzione in /, Playwright in e2e/) ------------------------------
# Due giri per lockfile, tenuti solo se riducono le vulnerabilità e non declassano niente
# (lock-downgrades.mjs: `--before` risolverebbe all'indietro le versioni più giovani):
#   1. tutte le gravità, versioni pubblicate da LOW_AGE_HOURS (30 giorni);
#   2. se restano HIGH/CRITICAL, versioni da MIN_AGE_HOURS (48h).
npm_count() {  # "<HIGH+CRITICAL> <totale>"
  npm audit --prefix "$1" --json 2>/dev/null \
    | jq -r '.metadata.vulnerabilities | "\((.high // 0) + (.critical // 0)) \(.total // 0)"'
}
npm_try() {  # $1 dir, $2 data --before, $3 descrizione; 0 = giro tenuto
  local dir=$1 b=$2 what=$3 orig h0 t0 h1 t1
  read -r h0 t0 < <(npm_count "$dir")
  ((t0 > 0)) || return 1
  orig=$(mktemp)
  cp "$dir/package-lock.json" "$orig"
  npm audit fix --prefix "$dir" --package-lock-only --ignore-scripts --before="$b" >/dev/null 2>&1 || true
  read -r h1 t1 < <(npm_count "$dir")
  if ! node .github/scripts/lock-downgrades.mjs "$orig" "$dir/package-lock.json" >/dev/null \
     || ! { ((h1 < h0)) || { ((h1 == h0)) && ((t1 < t0)); }; }; then
    cp "$orig" "$dir/package-lock.json"; rm -f "$orig"; return 1
  fi
  rm -f "$orig"
  say "- **npm \`$dir\`** ($what): vulnerabilità da $t0 a $t1, HIGH/CRITICAL da $h0 a $h1 (versioni pubblicate prima di $b)"
}
for dir in . e2e; do
  [[ -f "$dir/package-lock.json" ]] || continue
  npm_try "$dir" "$before_low" "tutte le gravità, attesa ${LOW_AGE_HOURS}h" || true
  read -r h _ < <(npm_count "$dir")
  if ((h > 0)); then
    npm_try "$dir" "$before" "HIGH/CRITICAL, attesa ${MIN_AGE_HOURS}h" || true
    read -r h _ < <(npm_count "$dir")
    ((h > 0)) && residual "- npm \`$dir\`: $h HIGH/CRITICAL senza correzione applicabile (\`npm audit --prefix $dir\`)"
  fi
done

# --- Composer (strumenti di sviluppo) ---------------------------------------------
# Advisory HIGH/CRITICAL: versioni da 48h; le altre (o senza gravità): 30 giorni.
cadv() {  # $1 = high | low: pacchetti con advisory di quella fascia
  composer audit --locked --format=json --no-interaction 2>/dev/null | jq -r --arg band "$1" '
    .advisories // {} | to_entries[]
    | select(((.value | map(.severity // "" | ascii_downcase)) | any(. == "high" or . == "critical"))
             == ($band == "high"))
    | .key' || true
}
composer_try() {  # $1 fascia, $2 limite (epoch), $3 ore
  local band=$1 lim=$2 hours=$3 pkgs young after
  pkgs=$(cadv "$band")
  [[ -n "$pkgs" ]] || return 0
  cp composer.lock composer.lock.autofix-orig
  # shellcheck disable=SC2086
  composer update $pkgs -W --no-install --no-scripts --no-plugins --no-interaction --no-progress >/dev/null 2>&1 || true
  young=$(jq -r --slurpfile old composer.lock.autofix-orig --argjson limit "$lim" '
    ($old[0] | [.packages[], ."packages-dev"[]] | map({(.name): .version}) | add) as $prev
    | [.packages[], ."packages-dev"[]]
    | map(select($prev[.name] != .version))
    | map(select((.time // "1970-01-01T00:00:00+00:00") | sub("\\+00:00$"; "Z") | fromdateiso8601 > $limit))
    | map("\(.name) \(.version)") | .[]' composer.lock)
  after=$(cadv "$band")
  if [[ -n "$young" ]]; then
    cp composer.lock.autofix-orig composer.lock
    residual "- composer ($band): correzione in attesa, versioni con meno di ${hours}h: $(tr '\n' ' ' <<<"$young")(\`force\` dal dispatch per applicarla subito)"
  elif [[ "$(wc -w <<<"$after")" -lt "$(wc -w <<<"$pkgs")" ]]; then
    say "- **composer** ($band, attesa ${hours}h): advisory corretti su $(comm -23 <(sort <<<"$pkgs") <(sort <<<"$after") | tr '\n' ' ')"
    [[ -n "$after" ]] && residual "- composer ($band): advisory senza correzione su $(tr '\n' ' ' <<<"$after")"
  else
    cp composer.lock.autofix-orig composer.lock
    residual "- composer ($band): advisory senza correzione applicabile su $(tr '\n' ' ' <<<"$pkgs")"
  fi
  rm -f composer.lock.autofix-orig
}
composer_try high "$limit" "$MIN_AGE_HOURS"
composer_try low "$limit_low" "$LOW_AGE_HOURS"

# --- Immagini base -------------------------------------------------------------------
vulns() {  # ID HIGH/CRITICAL con fix, uno per riga
  trivy image --quiet --skip-db-update --scanners vuln --ignore-unfixed --severity HIGH,CRITICAL \
    --format json "$1" | jq -r '[.Results[]?.Vulnerabilities[]?.VulnerabilityID] | unique | .[]'
}
trivy image --download-db-only --quiet

# $1 = repo (es. php), resto = file con `repo:tag@sha256:...`
image_fix() {
  local repo=$1; shift
  local ref tag cur new created c_ids n_ids fixed added
  ref=$(grep -hoE "(^|[[:space:]])${repo}:[^@[:space:]]+@sha256:[0-9a-f]{64}" "$@" | tr -d ' ' | sort -u || true)
  if [[ $(wc -l <<<"$ref") -ne 1 || -z "$ref" ]]; then
    residual "- $repo: riferimenti incoerenti tra $* ($(tr '\n' ' ' <<<"$ref"))"; return
  fi
  tag=${ref%@*}
  cur=${ref#*@}
  new=$(docker buildx imagetools inspect "$tag" --format '{{json .Manifest}}' | jq -r .digest)
  [[ "$new" =~ ^sha256:[0-9a-f]{64}$ ]] || { residual "- $repo: digest di $tag non leggibile"; return; }
  [[ "$new" == "$cur" ]] && { echo "$tag: digest già aggiornato"; return; }
  created=$(docker buildx imagetools inspect "$tag@$new" --format '{{json .Image}}' \
    | jq -r 'if has("created") then .created else (."linux/amd64".created // empty) end')
  if [[ -z "$created" ]] || (( $(date -u -d "$created" +%s) > limit )); then
    echo "$tag: digest nuovo creato $created, sotto l'età minima"; return
  fi
  c_ids=$(vulns "$tag@$cur")
  n_ids=$(vulns "$tag@$new")
  fixed=$(comm -23 <(sort <<<"$c_ids") <(sort <<<"$n_ids") | sed '/^$/d')
  added=$(comm -13 <(sort <<<"$c_ids") <(sort <<<"$n_ids") | sed '/^$/d')
  if [[ -z "$fixed" ]]; then
    echo "$tag: il digest nuovo non corregge HIGH/CRITICAL"; return
  fi
  if [[ -n "$added" ]]; then
    residual "- $tag: digest nuovo scartato, aggiunge $(tr '\n' ' ' <<<"$added")"; return
  fi
  sed -i "s|${tag}@${cur}|${tag}@${new}|g" "$@"
  say "- **$tag**: digest ${cur:7:12} → ${new:7:12} (creato $created), corregge $(wc -l <<<"$fixed") HIGH/CRITICAL: $(head -5 <<<"$fixed" | tr '\n' ' ')"
}
image_fix php docker/php/Dockerfile
image_fix mariadb docker/db/Dockerfile docker-compose.yml

[[ -s "$SUMMARY_FILE" ]] || echo "Nessuna correzione applicata."
