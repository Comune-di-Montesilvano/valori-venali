#!/usr/bin/env bash
# Correzioni autonome delle vulnerabilità con versione corretta (security-autofix.yml).
# Rete di sicurezza per quando Dependabot non apre l'alert o il cooldown di 7 giorni
# blocca la PR: eccezione voluta al cooldown, solo per vulnerabilità note, con età minima
# MIN_AGE_HOURS (48h) di ogni versione nuova. Preso da ComunicaPA (versione ridotta).
#
#   npm      advisory HIGH/CRITICAL di produzione → `npm audit fix --package-lock-only`
#            con `--before` (nessuna versione più giovane di 48h); tenuto se riduce le HIGH+.
#   composer advisory di `composer audit` → `composer update <pacchetti> -W` (solo lock);
#            scartato se una versione cambiata ha meno di 48h o se l'audit non migliora.
#   immagini php (runtime) e mariadb: digest più recente dello STESSO tag, solo se
#            pubblicato da 48h, se corregge almeno una HIGH/CRITICAL con fix e non ne
#            aggiunge (Trivy sui due digest). mariadb sempre uguale in docker/db e compose.
#
# Modifica solo i file del working tree; il commit lo fa il workflow con gh-commit.mjs
# (allowlist). Riepilogo markdown in $SUMMARY_FILE, residui in $RESIDUAL_FILE.
# Variabili: FORCE=true salta l'età minima; MIN_AGE_HOURS (default 48).
# Richiede: npm, composer, docker (buildx imagetools), trivy, jq.
set -euo pipefail

MIN_AGE_HOURS="${MIN_AGE_HOURS:-48}"
FORCE="${FORCE:-false}"
SUMMARY_FILE="${SUMMARY_FILE:-autofix-summary.md}"
RESIDUAL_FILE="${RESIDUAL_FILE:-autofix-residual.md}"
: > "$SUMMARY_FILE"
: > "$RESIDUAL_FILE"
limit=$(date -u -d "-${MIN_AGE_HOURS} hours" +%s)
[[ "$FORCE" == true ]] && limit=$(date -u +%s)
before=$(date -u -d "@$limit" +%Y-%m-%dT%H:%M:%SZ)
say() { echo "$*" | tee -a "$SUMMARY_FILE"; }
residual() { echo "$*" | tee -a "$RESIDUAL_FILE"; }

# --- npm (asset di produzione) ---------------------------------------------------
npm_high() {
  npm audit --omit=dev --json 2>/dev/null \
    | jq '(.metadata.vulnerabilities.high // 0) + (.metadata.vulnerabilities.critical // 0)'
}
n0=$(npm_high)
if ((n0 > 0)); then
  orig=$(mktemp)
  cp package-lock.json "$orig"
  npm audit fix --omit=dev --package-lock-only --ignore-scripts --before="$before" >/dev/null 2>&1 || true
  n1=$(npm_high)
  if ((n1 < n0)); then
    say "- **npm**: HIGH/CRITICAL di produzione da $n0 a $n1 (\`npm audit fix\`, versioni pubblicate prima di $before)"
  else
    cp "$orig" package-lock.json
  fi
  rm -f "$orig"
  ((n1 > 0)) && residual "- npm: $n1 HIGH/CRITICAL di produzione senza correzione applicabile (\`npm audit --omit=dev\`)"
fi

# --- Composer (strumenti di sviluppo) ---------------------------------------------
cadv() { composer audit --locked --format=json --no-interaction 2>/dev/null | jq -r '.advisories | keys[]?' || true; }
pkgs=$(cadv)
if [[ -n "$pkgs" ]]; then
  cp composer.lock composer.lock.autofix-orig
  # shellcheck disable=SC2086
  composer update $pkgs -W --no-install --no-scripts --no-plugins --no-interaction --no-progress >/dev/null 2>&1 || true
  young=$(jq -r --slurpfile old composer.lock.autofix-orig --argjson limit "$limit" '
    ($old[0] | [.packages[], ."packages-dev"[]] | map({(.name): .version}) | add) as $prev
    | [.packages[], ."packages-dev"[]]
    | map(select($prev[.name] != .version))
    | map(select((.time // "1970-01-01T00:00:00+00:00") | sub("\\+00:00$"; "Z") | fromdateiso8601 > $limit))
    | map("\(.name) \(.version)") | .[]' composer.lock)
  after=$(cadv)
  if [[ -n "$young" ]]; then
    cp composer.lock.autofix-orig composer.lock
    residual "- composer: correzione in attesa, versioni con meno di ${MIN_AGE_HOURS}h: $(tr '\n' ' ' <<<"$young")(\`FORCE\` dal dispatch per applicarla subito)"
  elif [[ "$(wc -w <<<"$after")" -lt "$(wc -w <<<"$pkgs")" ]]; then
    say "- **composer**: advisory corretti su $(comm -23 <(sort <<<"$pkgs") <(sort <<<"$after") | tr '\n' ' ')"
    [[ -n "$after" ]] && residual "- composer: advisory senza correzione su $(tr '\n' ' ' <<<"$after")"
  else
    cp composer.lock.autofix-orig composer.lock
    residual "- composer: advisory senza correzione applicabile su $(tr '\n' ' ' <<<"$pkgs")"
  fi
  rm -f composer.lock.autofix-orig
fi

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
