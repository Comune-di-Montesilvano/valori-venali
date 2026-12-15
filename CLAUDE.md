# CLAUDE.md — Valori Venali Aree Fabbricabili

Strumento web per il calcolo dei valori venali delle aree fabbricabili, ad uso dei Comuni italiani per l'accertamento IMU/ICI (DL 504/1992). Usa dati OMI dell'Agenzia delle Entrate.

## Stack

- **Backend:** PHP 8.6 (`php:8.6-apache`: **senza mbstring**, niente `mb_*`; lunghezze UTF-8 con `peepLunghezza()`), Apache 2.4
- **Database:** MariaDB 11 (custom image con initdb embedded)
- **Frontend:** Bootstrap Italia (versione in `package.json`, **self-hosted**: installato via npm in uno stage del Dockerfile, servito da Apache su `/assets/bootstrap-italia` via `Alias` a `/opt/assets` — fuori dal DocumentRoot, così il bind mount di `src/` in dev non lo nasconde). Font locali via `window.__PUBLIC_PATH__` + `bootstrap.loadFonts()`. Nessun CDN/Google Fonts (GDPR: niente IP dei cittadini a terzi)
- **Infra:** Docker Compose (named volumes, no bind mount)
- **CI/CD:** GitHub Actions — lint + build + smoke test + Trivy + audit; Dependabot giornaliero con auto-merge patch/minor via merge queue; release firmate (cosign + SLSA/SBOM); `:latest` ricostruita solo su tag o aggiornamento dipendenze
- **Registry:** `ghcr.io/<owner>/valori-venali:latest`

## Avvio rapido

### Sviluppo (build locale)

```bash
cp .env.example .env
# Configura .env con i dati del comune e le credenziali
docker compose up -d --build
# App disponibile su http://localhost:<APP_PORT>
```

### Produzione (immagine prebuilt da GHCR)

Nel `docker-compose.yml`, sostituire il blocco `build:` del servizio `app` con:

```yaml
image: ghcr.io/comune-di-montesilvano/valori-venali:latest
```

### Comandi Docker utili

```bash
docker compose logs -f                                        # log in tempo reale
docker compose exec db mariadb -u vvenali -p valori_venali   # accesso MariaDB
docker compose down -v                                        # spegni e rimuovi volumi
docker compose pull                                           # aggiorna immagine GHCR
```

### Sviluppo e test

- `composer test` / `composer stan` - PHPUnit / PHPStan livello 8 (`src` + `tests`); servono PHP 8.5+ (la CI usa la versione del `FROM php:` di produzione; PHPUnit richiede mbstring, che l'immagine 8.6 non ha: i test unitari non coprono quell'assenza, la coprono smoke ed e2e) + `composer install`
- e2e in locale: `npm ci --prefix e2e && npx --prefix e2e playwright install chromium`, `docker build -f docker/php/Dockerfile -t vv-e2e .`, poi `E2E_PORT=18190 MSYS_NO_PATHCONV=1 bash .github/scripts/e2e.sh vv-e2e` (18090 occupata da rubrica-remota). `@playwright/test` fissato in `e2e/package-lock.json` (Dependabot npm `/e2e`), Chromium della stessa versione
- `tests/bootstrap.php` carica solo funzioni pure (niente config/DB): logica nuova → funzione in `src/includes/` + test, non dentro le pagine
- `docker-compose.override.yml` (dev) builda l'app in locale e monta `./src`: `docker compose up` NON usa `:latest`. Per confrontare con la produzione avviare l'app con `docker run ... ghcr.io/comune-di-montesilvano/valori-venali:latest` sulla rete del compose
- Lavoro su branch + PR, merge con `gh pr merge --squash --auto` (→ merge queue; "merge strategy is set by the merge queue" non è un errore). Mai push su master. Titolo/descrizione PR e commit **in italiano**
- Nuovo required check: va aggiunto al ruleset `master` (id 26067059, `gh api -X PUT repos/.../rulesets/26067059`) e deve girare su `merge_group`

## Struttura del progetto

```
src/                        # Apache DocumentRoot
├── index.php               # Calcolatore pubblico (form + formula)
├── api_omi.php / api_peep.php # API JSON (PEEP solo con PEEP_ENABLED=true)
├── login.php / logout.php  # Autenticazione admin
├── robots.php / sitemap.php# SEO dinamico (rewrite via .htaccess)
├── includes/
│   ├── config.php          # Costanti app (DB, URL, comune, SEO)
│   ├── db.php              # Singleton PDO + helper query
│   ├── calcolo.php         # Formula valore venale (funzioni pure, testate)
│   ├── omi_csv.php         # Parsing CSV OMI (funzioni pure, testate)
│   └── auth.php            # Sessioni, CSRF, login, seedAdmin()
├── layout/
│   ├── header.php          # <head> + navbar Bootstrap Italia
│   └── footer.php          # Footer con versione
└── admin/                  # Area protetta (requireAuth())
    ├── dashboard.php        # KPI e statistiche
    ├── importa_omi.php      # Import CSV dati OMI (max 20MB)
    ├── parametri_omi.php    # Zone urbanistiche e coefficienti destinazione
    ├── coefficienti_abbattimento.php  # Coefficienti stato conservativo
    ├── fogli_omi.php        # Mapping fogli catastali → zone OMI
    ├── backup.php           # Export/backup per tabella (OMI, destinazioni, fogli, peep_*): il ripristino fa DROP+CREATE delle tabelle nel file; utenti e impostazioni esclusi
    └── peep_*.php           # Modulo PEEP: edifici, comparti, coefficienti ISTAT (peep_init.php = auth + 404 se spento)
```

## Formula di calcolo

```
Valore Venale = Superficie (mq) × Valore OMI (€/mq) × Coeff. Destinazione × Coeff. Abbattimento
```

- **Valore OMI:** min, medio o max in base alla configurazione della zona
- **Montesilvano:** logica speciale → VMR = 20% del valore OMI, con deduzione opzionale costi adeguamento
- **Unica implementazione:** `src/includes/calcolo.php` (`valoreOmi`, `calcolaValoreVenale`, `valoreRiscatto`), usata da `index.php` e `api_omi.php` — mai duplicare la formula. Medio = (min+max)/2 **senza arrotondamento** (fino a v2.5.0 l'API arrotondava all'intero). API: `oneri_adattamento=1` opzionale, `VALORE` = valore unitario €/m²

### Modulo PEEP (opzionale, `PEEP_ENABLED`)

- Nuova colonna su tabelle `peep_*`: nel `CREATE TABLE` **e** `ALTER TABLE … ADD COLUMN IF NOT EXISTS` in `peepSchema()`, più il controllo su `information_schema.columns` (DB esistenti e backup vecchi ripristinati)
- Zona PRG dei comparti: scheda "Destinazione urbanistica" della particella su montesilvano.geoportal.it (Cerca Dati Territoriali → Cerca una Particella)
- `api_peep.php` = API del simulatore form.io del sito (riscatto/affrancazione aree PEEP), contratto identico al legacy `servizi…/api/peep.php` (chiavi testate in `tests/PeepTest.php`). Formula pura in `src/includes/peep.php`, DB e schema runtime (`peepSchema()`, tabelle `peep_*`) in `peep_db.php`; lettura OMI condivisa con `api_omi.php` in `omi_lookup.php`
- Correzioni normative rispetto al legacy (ATC ≤ durata, vetustà trentennale per le convenzioni di 99 anni, niente arrotondamenti intermedi; CRVs ×0,5 ritirato il 10/12/2026 su indicazione dell'ufficio): spec `docs/superpowers/specs/2026-12-09-modulo-peep-design.md`. ×0,75 confermato dall'ufficio. Valore dell'area = calcolatore pubblico con la **zona PRG del comparto** (`peep_comparti.id_destinazione`, terreno edificabile "puro"); NULL → destinazione PEEP di Impostazioni, segnalato nei controlli
- Importi con `arrotondaImporto()` / `formattaImporto()` (`calcolo.php`), mai `round()`/`number_format()` diretti: da PHP 8.4 `round(65.1*0.45, 2)` = 29,29 (vale per calcolatore, `api_omi.php` e PEEP)
- `.github/scripts/peep-confronto.php <legacy> <nuovo>`: confronto su tutti gli edifici, exit 1 su differenze non attese
- Admin (fase 2): logica pura (soglie 1.000-6.000 € per 50 ‰, CSV ISTAT, validazione form, causa anomalia) in `peep_admin.php` + `tests/PeepAdminTest.php`; scritture in `peep_db.php`; il calcolo di un edificio è `peepCalcolaEdificio()` (API e cruscotto). Import ISTAT = anteprima in sessione con token monouso → sostituzione in transazione; aggiornamento mensile dal form (FOI nuovo / FOI riferimento → `peepRicalcolaIstat()`, FOI ricordato in `PEEP_ISTAT_FOI`/`PEEP_ISTAT_FOI_MESE`)

## Database

| Tabella | Contenuto |
|---------|-----------|
| `valori_omi` | Valori OMI importati da CSV (Periodo, Zona, Tipologia, Stato, min/max) |
| `omi_abbattimenti` | Coefficienti stato conservativo (1.0 ottimo → 0.5 pessimo) |
| `omi_destinazione_urbanistica` | Zone urbanistiche PRG + coefficienti destinazione |
| `fogli_zone_omi` | Mapping fogli catastali → zone OMI |
| `users` | Account admin con password bcrypt |
| `peep_comparti` / `peep_edifici` / `peep_indici_istat` | Modulo PEEP (create a runtime solo con `PEEP_ENABLED`, `peepSchema()`) |

Schema inizializzato automaticamente da `initdb/01_schema.sql`.

## Variabili d'ambiente (.env)

Le variabili critiche da impostare per ogni Comune:

| Variabile | Descrizione |
|-----------|-------------|
| `COMUNE_NOME` | Nome del Comune (usato in header, SEO, titolo pagine) |
| `COMUNE_PROVINCIA` | Sigla provincia |
| `APP_URL` | URL base dell'applicazione (canonical tag, redirect) |
| `APP_SECRET` | Chiave sessioni (min 32 caratteri) |
| `APP_ADMIN_USER` / `APP_ADMIN_PASS` | Credenziali admin (seedate automaticamente) |
| `DB_*` | Connessione MariaDB |

## Sicurezza

- Tutte le route admin protette da `requireAuth()` in `src/includes/auth.php`
- CSRF token su tutti i form POST (`verifyCsrf()` all'inizio di ogni handler POST — `impostazioni.php` ne era privo fino al 2026-10)
- Upload grandi (backup, CSV OMI/ISTAT): il proxy di produzione accetta richieste ≤ 1 MB → form con `data-chunk-upload`, `js/upload-chunk.js` invia pezzi da 512 KB a `admin/upload_chunk.php` (auth + CSRF, cartella in `/tmp` legata a sessione+id, max 25 MB), la pagina legge il file con `uploadFile()` (`includes/upload_chunk.php`), mai `$_FILES` diretto
- Upload logo/favicon: estensione da allowlist + `getimagesize()`, mai l'estensione del client (prima: `logo.php` caricabile ed eseguibile). `/uploads` ha PHP spento (`conf-available/uploads.conf`), lo smoke test lo verifica
- Runtime: immagine `USER www-data`, Apache resta su **80** (sysctl `net.ipv4.ip_unprivileged_port_start=0`, default Docker ≥ 20.10, dichiarato nel compose). Compose: `read_only`, `cap_drop: ALL`, `no-new-privileges`, tmpfs `/tmp` `/var/run/apache2` `/var/lock/apache2`; DB con le 5 capability dell'entrypoint. Codice di proprietà root, scrivibile solo `uploads/`
- **Il compose su master è quello di produzione**: Portainer lo scarica da git in automatico, mentre `:latest` cambia solo su tag/Dependabot. Ogni modifica al compose deve funzionare **sia con l'immagine `:latest` attuale sia con la prossima** (2026-10: porta 8080 + `cap_drop: ALL` su master con `:latest` ancora root/80 avrebbe rotto la produzione). Esempio: `cap_add: [SETUID, SETGID]` è servito sull'app finché `:latest` era v2.4.x (master Apache root), tolto dopo v2.5.0 (prima release `USER www-data`)
- PDO prepared statements ovunque
- Cookie sessione: HttpOnly, SameSite=Strict, Secure se HTTPS
- Admin: `noindex, nofollow` via robots.php

## Task comuni

**Aggiornare dati OMI:** Admin → Importa OMI → upload CSV nel formato portale Sister
**Aggiungere zona urbanistica:** Admin → Parametri OMI
**Modificare coefficienti abbattimento:** Admin → Coefficienti Abbattimento
**Mappare fogli catastali:** Admin → Fogli OMI

## Infrastruttura Docker

| Servizio | Immagine | Note |
|---------|---------|------|
| `db` | Custom `docker/db/Dockerfile` | MariaDB 11 + `initdb/` embedded nell'immagine |
| `app` | Custom `docker/php/Dockerfile` | PHP 8.6-Apache, pubblicata su GHCR |

**Volumi:**
- `db_data` — dati MariaDB
- `app_code` — codice applicativo
- `app_uploads` — CSV e upload persistenti

Lo schema DB è incluso nell'immagine `db` (non serve bind mount su `initdb/`).

## CI/CD

**Dal 2026-10-28 allineata alla baseline di sicurezza di ComunicaPA** (`Comune-di-Montesilvano/ComunicaPA/docs/ci-cd-security-baseline.md`). Sostituisce lo split del 2026-09 (`publish-latest.yml` settimanale e `dependabot-update-branches.yml` rimossi).

**Regola di `:latest`** (decisione del maintainer): cambia **solo** con un nuovo tag `v*` oppure con aggiornamenti delle dipendenze (merge Dependabot, patch Debian, CVE con fix). Lavoro umano non taggato non va **mai** su `:latest`. Target = ultimo tag + i commit `dependabot[bot]` (o `comune-montesilvano-bot[bot]`: lockfile-refresh/security-autofix) che lo seguono su master (`--first-parent`) fino al primo commit umano non rilasciato; contano **solo i commit che toccano l'immagine** (`src/`, `docker/php/`, `package*.json`, `.dockerignore`): un commit umano su CI/compose/docs/initdb non blocca, un bump Dependabot di Action/compose/`docker/db` non sposta il target (niente rebuild di un'immagine identica). Bump dell'immagine dopo un commit umano che la tocca → issue "Aggiornamenti Dependabot in attesa di tag", si sbloccano col tag. `APP_VERSION` = `vX.Y.Z` o `vX.Y.Z+deps.<sha>`. **I tag `v*` li crea solo l'umano**, dopo aver aggiunto la sezione in `CHANGELOG.md` (note per gli utenti con impatto dell'aggiornamento: criterio OpenSSF `release_notes`).

- **`test.yml`** — PR + `merge_group` + dispatch: `PHP Lint`, `PHP Tests` (composer install dal lock, `composer audit`, PHPStan livello 8 su `src`+`tests`, PHPUnit con `failOnDeprecation` e copertura pcov di `src/includes` (informativa, nessuna soglia: riepilogo nel summary, HTML come artifact `coverage-<run_id>` solo in coda, 7 gg); test della formula e del parser CSV anche a input casuali con seme fisso — Scorecard non rileva fuzzing PHP, il punteggio Fuzzing resta 0), `Docker Build Test` (Trivy config bloccante, `.trivyignore` vuoto → build no push con `PKG_REFRESH` → smoke test `.github/scripts/smoke-test.sh` (smoke DB = solo `initdb/`: `omi_destinazione_urbanistica` vuota, i dati di prova li inserisce lo script; porta/utente letti dall'immagine: le immagini non-root girano con le restrizioni del compose; controlla anche il corpo delle pagine — con `display_errors` un Fatal esce con 200 — il token CSRF, codice read-only e PHP bloccato in uploads) → **e2e Playwright** `.github/scripts/e2e.sh` (stack proprio con dati di prova: destinazione `E2E-B1`, foglio 1 → B1; test in `e2e/tests/` in ordine: login errato, import CSV OMI >1 MB che deve arrivare a pezzi ≤1 MB, calcolatore 15.000,00 €/oneri 14.250,00 €, API = stesso valore unitario; ogni pagina fallisce su errore JS, 5xx o errore PHP nel corpo; report HTML come artifact solo se fallisce) → Trivy image bloccante HIGH/CRITICAL con fix).
- **`security.yml`** — PR, coda, push master, giornaliero 05:00: `dependency-review` (solo PR, high), `npm-audit` (`--omit=dev --audit-level=high`), `trivy-fs` (vuln+secret+misconfig, SARIF `trivy-fs`), `semgrep` (SAST PHP: `p/php` + `p/security-audit`, bloccante su ogni risultato, SARIF `semgrep`; immagine fissata in `docker/semgrep/Dockerfile` — mai costruito, solo per Dependabot, **non sotto `.github/`**: Dependabot non può scriverci, la PR viene rifiutata con 400 "invalid or unauthorized changes"; falsi positivi con `// nosemgrep: <rule-id>` + motivazione nel codice; il SARIF li contiene come `suppressions` e code scanning li aprirebbe comunque come alert → filtrati con `jq` prima dell'upload).
- **`release.yml`** — tag `v*`, giornaliero 04:30 UTC, dispatch (`rebuild_latest`, `dry_run`). `setup` (tag → `vX.Y.Z` + `latest` se è il tag più alto; altrimenti `.github/scripts/rebuild-check.sh`: cause a revision di latest ≠ target, b `apt list --upgradable`, c Trivy HIGH/CRITICAL con fix; nessuna causa = skip; errore di verifica = causa) → `build-push` (push **solo per digest**, Trivy: tag bloccante, rebuild solo **non regressione** rispetto a `:latest` (stesso pacchetto+CVE con fix, `comm` su JSON Trivy; come ComunicaPA #289: un rebuild fermato da una CVE non correggibile bloccava anche le altre correzioni), SBOM CycloneDX, `attest-build-provenance` + `attest-sbom`, `cosign sign` keyless; cache registry `:buildcache`) → `smoke` (smoke-test sul digest, script da questo commit, initdb/compose dalla sorgente) ∥ `e2e` (Playwright sul digest, test e script **dalla sorgente** dell'immagine, saltato se la sorgente non ha `e2e/`; solo se `code_changed` = tag, `rebuild_latest` o causa a di `rebuild-check.sh`; sole patch OS/CVE → saltato; harden-runner `block` con host Playwright/npm/apt Ubuntu presi dal log audit di test.yml) → `publish` (`imagetools create`: tag solo ora; `!cancelled()`, smoke verde ed e2e `success`/`skipped`: e2e rosso = `latest` invariato, nessun bypass) → `github-release` (solo tag: note generate, asset SBOM + bundle Sigstore provenance/SBOM + digest + `SHA256SUMS`, `--latest` solo se il tag è anche `:latest`; testo = sezione `## [vX.Y.Z]` di `CHANGELOG.md` estratta da `.github/scripts/release-notes.sh` + elenco PR generato. Se la sezione manca `setup` fallisce subito sul tag: niente build né publish, si cancella il tag, si scrive la sezione, si ritagga; v2.6.0 è la prima con release, le precedenti non ce l'hanno). Rebuild automatico → `latest` + `latest-YYYYMMDD` (rollback). Rebuild con regressione → fermo; con CVE residue → `latest` pubblicata e issue "Vulnerabilità non risolvibile con un rebuild" (chiusa dal primo rebuild pulito); rebuild per la sola causa c che non corregge nessuna CVE → `publish=false`, smoke/publish saltati (niente `latest` identica con digest nuovo ogni giorno).
- **`dependabot-automerge.yml`** — patch/minor `gh pr merge --auto` col token della GitHub App → merge queue; major e cambio del tag `php` (8.6→8.7, minor per Dependabot, upgrade runtime per noi) → commento, resta aperta; digest sullo stesso tag → auto-merge.
- **Bot di manutenzione (dal 2026-12, presi da ComunicaPA)**: tutti committano con `.github/scripts/gh-commit.mjs` (GraphQL `createCommitOnBranch` col token della GitHub App: commit «Verified», nessuna credenziale git nel runner, **allowlist di file**: un tool che scrive altrove fa fallire il commit; test `node --test '.github/scripts/test/*.test.mjs'` in `PHP Tests`) e aprono PR in auto-merge → merge queue. I loro commit (autore `comune-montesilvano-bot[bot]`) contano come aggiornamenti dipendenze per `:latest` (`DEPS_AUTHORS` in `rebuild-check.sh`).
  - **`lockfile-refresh.yml`** (02:00 UTC): transitive npm (`--before` 30 gg; lock saltato se npm non risolve, es. pin esatto più giovane, o se **declasserebbe** versioni già nel lock: `lock-downgrades.mjs`, `npm update --before` risolve da zero) e Composer (scartato se una versione cambiata ha `time` < 30 gg) → PR `deps/lockfile-refresh`.
  - **`security-autofix.yml`** (02:30 UTC, Sicurezza fallita su master, dispatch `force`/`dry_run`; logica in `.github/scripts/security-autofix.sh`): eccezione all'attesa solo per vulnerabilità note: HIGH/CRITICAL con versioni ≥48h, altre gravità ≥30 gg (ComunicaPA #540). npm `/` ed `e2e/` (`npm audit fix --before`, prima 30 gg su tutto poi 48h se restano HIGH+, giro tenuto solo se riduce le vulnerabilità e non declassa), Composer (`composer update <pkg> -W`, 48h/30 gg per gravità dell'advisory), digest più recente dello **stesso tag** di `php` e `mariadb` (docker/db + compose insieme) se corregge HIGH/CRITICAL e non ne aggiunge → PR sul branch fisso `security-autofix`. Residui e PR ferma >24h → issue "Autofix sicurezza: intervento manuale" (chiusa quando vuota).
  - **`requeue-green-prs.yml`** (fine Test/Sicurezza su PR + ogni ora): accoda le PR con auto-merge, verdi, `CLEAN` ma fuori coda (GitHub a volte non le accoda), max 1 uscita dalla coda per check rossi; PR senza auto-merge mai toccate. Accoda con `--disable-auto` + `--auto`: con l'auto-merge già attivo `gh pr merge N` esce 0 senza accodare (ComunicaPA #538).
  - **`trivy-version-check.yml`** (lunedì; API GitHub anonima a volte 403 per rate limit → ripiego sul feed `releases.atom`): Trivy nuovo da ≥30 gg → PR `trivy-version/<tag>` in auto-merge (permesso `workflows`); chiude le vecchie issue "Aggiornare Trivy a …".
- **`security-alerts.yml`** — giornaliero 06:00 + push: alert CodeQL/Trivy high/critical aperti su master → run fallita + issue (non required).
- **`scorecard.yml`** (OpenSSF, pubblico), **`ghcr-cleanup.yml`** (domenica: digest orfani, tiene 30 tag datati `latest-`/`weekly-`; dispatch = dry-run), **`publiccode-validate.yml`**.
  - **`mariadb-major-check.yml`** (lunedì): issue "Nuova major LTS di MariaDB: N (fissata M)" quando `mariadb:lts` di Docker Hub passa a una major più alta di quella del compose; una sola volta per major (anche se chiusa). Major non LTS citate, nessuna issue.
- **Regola (ComunicaPA #541): ogni versione fissata ha chi la aggiorna o la segnala.** PHP e Node della CI non sono fissati a parte: letti da `FROM php:X.Y` / `FROM node:N` di `docker/php/Dockerfile` (Dependabot docker), quindi CI = produzione (era PHP 8.5 in CI con 8.6 in prod). Cosign di `verify-image.sh` letto dal servizio `verify-image` del compose (`COSIGN_IMAGE` per usarlo senza checkout). Pin nuovo → aggiungerlo a Dependabot o a un workflow di controllo.
- Verifica firma prima del deploy: `.github/scripts/verify-image.sh <tag>`, oppure automatica nel compose con `VERIFY_IMAGES=true` (servizio one-shot `verify-image`, cosign `-dev` per avere la shell; l'app ha `depends_on: service_completed_successfully`; default `false` = esce subito con 0).

**Regole per ogni workflow**: `permissions: contents: read` in testa, scritture solo nel job; action pinnate per SHA (`sha_pinning_required` sul repo); `persist-credentials: false`; primo step `step-security/harden-runner` (`audit` ovunque, `block` con `allowed-endpoints` nei job di `release.yml` — release fallita per "blocked" → host nel log del post-step, aggiungerlo se legittimo); `timeout-minutes`; Trivy a **versione fissa** (`v0.76.1`, in test/security/release/security-autofix, aggiornato da `trivy-version-check.yml` — `version: latest` non più usato); input non fidati via `env:`.

**Dipendenze**: `dependabot.yml` giornaliero 01:00 Europe/Rome, gruppi minor/patch per ecosistema (docker `/docker/php`+`/docker/db`+`/docker/semgrep`, docker-compose, npm, composer, github-actions), attesa 30 gg (`semver-major-days: 60` **solo npm e composer**, ComunicaPA #540: per docker/github-actions è invalido → Dependabot non parte, errore visibile solo su `/network/updates`). MariaDB major ignorate (restiamo su 11 LTS). Immagini base fissate per **digest** (Dockerfile e compose). Security updates (repo setting) senza cooldown.

**Merge queue**: master protetto da ruleset (PR obbligatoria, squash, merge queue, required check `PHP Lint`, `PHP Tests`, `Docker Build Test`, `dependency-review`, `npm-audit`, `trivy-fs`, `semgrep`, regola code scanning, nessun bypass). I required check devono girare su `merge_group`; un job saltato per `if:` vale verde, un job matrice saltato no. Mai `publiccode.yml validation` come required (path-filtered).

**GitHub App per le dipendenze** (`comune-montesilvano-bot`, la stessa di ComunicaPA): permessi repo Contents RW, Pull requests RW, Workflows RW. Secret `DEPS_APP_CLIENT_ID` + `DEPS_APP_PRIVATE_KEY` **sia in Actions sia in Dependabot**.

**Impostazioni repo** (verifica come da baseline §1): token default `read`, secret scanning + push protection, PVR, CodeQL default setup (solo `actions`: PHP non supportato), allowed actions `selected` (contano anche quelle annidate, es. `aquasecurity/setup-trivy` dentro `trivy-action`: una nuova action di terze parti va aggiunta all'elenco o il workflow fallisce), solo squash, `delete_branch_on_merge`.

**Lezione 2026-10 (immagine stantia)**: con publish solo su tag, `:latest` aveva 260 CVE HIGH/CRITICAL correggibili mentre la base fresca ne aveva 0. Gli alert Dependabot **non** coprono i pacchetti OS dell'immagine e gli alert code-scanning non mandano email: l'unico avviso affidabile è un controllo schedulato che fallisce (ora `release.yml` causa b/c + `security-alerts.yml`).

**Storico bug**: su `pull_request` `GITHUB_REF` è `refs/pull/N/merge`, non `refs/heads/*` — da tenere a mente se si reintroduce logica branch-based. Con `format: sarif` trivy-action ignora `severity` senza `limit-severities-for-sarif: true`.

## Versione

Attuale: **3.4.1** (ultimo tag; il badge viene da `APP_VERSION` in build) — vedere `src/layout/footer.php` per il badge versione.
