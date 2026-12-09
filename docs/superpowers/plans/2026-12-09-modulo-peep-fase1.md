# Modulo PEEP — Fase 1 (API) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** `src/api_peep.php` in valori-venali che sostituisce `servizi…/api/peep.php` con contratto e risultati identici, dati PEEP nel DB di valori-venali.

**Architecture:** Formula PEEP in funzioni pure (`src/includes/peep.php`, testate) che riusano `calcolaValoreVenale()`; accesso DB e schema runtime in `src/includes/peep_db.php`; lettura OMI estratta da `api_omi.php` in una funzione condivisa. Modulo attivo solo con `PEEP_ENABLED=true`.

**Tech Stack:** PHP 8.5, MariaDB 11, PDO, PHPUnit, PHPStan 8, bash smoke test.

**Spec:** `docs/superpowers/specs/2026-12-09-modulo-peep-design.md`

## Global Constraints

- Mai duplicare la formula del valore venale: il valore al mq PEEP passa da `calcolaValoreVenale()`.
- Output di `api_omi.php` invariato (stessi campi, stessi valori).
- Contratto `action=calcolo`: array di **un** elemento con tutte le chiavi legacy, stessi nomi e annidamenti (elenco in Task 2).
- Fuso orario del calcolo: `Europe/Rome` (il legacy usa `strtotime`/`time()` sul server italiano).
- Default impostazioni: `PEEP_ID_DESTINAZIONE=111`, `PEEP_ID_ABBATTIMENTO=0` (id inesistente → coefficiente 1, come oggi in produzione), `PEEP_IMPORTO_DIRITTI=120`.
- Nessun dato PEEP (comparti/edifici/ISTAT) nel repo; fixture di test solo numeri.
- Compose su master deve funzionare con `:latest` attuale: solo aggiunta di `PEEP_ENABLED: ${PEEP_ENABLED:-false}`.
- PHPStan livello 8 su `src`+`tests`, PHPUnit con `failOnDeprecation`, semgrep pulito (`// nosemgrep: <rule> ` + motivazione solo per falsi positivi).
- Comandi PHP in locale: `MSYS_NO_PATHCONV=1 docker run --rm -v "$(pwd -W):/app" -w /app vv-dev sh -c 'git config --global --add safe.directory /app; vendor/bin/phpunit'` (idem `vendor/bin/phpstan analyse`).

## Review Focus

1. **Rebuild di `:latest` da un tag vecchio** con lo smoke test di questo commit: l'immagine non ha `api_peep.php` → lo smoke test non deve fallire. Test: in Task 3 i controlli PEEP partono solo se il file esiste nell'immagine.
2. **`durata = 0`** su un comparto (il legacy va in DivisionByZero → 500): affrancazione 0, coefficiente 0, nessun errore. Test in Task 1.
3. **Foglio non mappato in `fogli_zone_omi` o zona senza OMI**: legacy restituisce valore 0 e calcolo completo (riscatto 0, affrancazione 0), non errore. Test in Task 2 (`omi = null`).
4. **Data convenzione assurda (`0195-03-04`)**: nessun crash, risultato come il legacy (affrancazione negativa riportata). Test in Task 1.
5. **Parametri non numerici** (`foglio=abc`, `particella=` vuoto, `id_edificio=-1`): 404 JSON `Edificio non trovato`, mai 500. Test in Task 3 (smoke).

---

## Modifiche dopo la revisione normativa (2026-12-09, prevalgono sui task)

Vedi spec, sezione "Correzioni rispetto al legacy". Effetti sui task:

- Task 1, `peepRiscatto`: `oneri_concessione_quota = round(corrispettivo × istat / 1936,27 × superficie × millesimi/1000, 2)` senza arrotondamento intermedio; `oneri_concessione_rivalutato` non arrotondato; `oneri_concessione_mq_rivalutato` arrotondato a 2 solo per la visualizzazione. Valori attesi edificio 1: `oneri_concessione_quota = 4529.89`, `riscatto_netto = 45042.11`.
- Task 1, firma: `peepAffrancazione(float $riscattoNetto, DateTimeImmutable $dataConvenzione, DateTimeImmutable $dataCalcolo, int $durata, bool $dirittoSuperficie): array` — `differenza_in_anni` = ATC limitato a `[0, durata]`; `coefficiente_superficie` (nuova chiave) = 0,5 se `$dirittoSuperficie` e `60 <= durata <= 99`, altrimenti 1; `corrispettivo = round(riscattoNetto × 0,5 × (durata − ATC)/durata × coefficiente_superficie, 2)` (≥ 0). `giorni_differenza` resta il valore grezzo.
- Task 1, test: `testCrvsSuperficie`, `testCrvsNonSuperficieODurataFuoriRange` (durata 50 o 100 → coeff 1), `testConvenzioneScadutaAffrancazioneZero`, `testConvenzioneAnno0195` → corrispettivo 0 (non più negativo).
- Task 2: `k_riscatto = 0` se `comparto.riscatto != 1`; test `testCompartoInProprietaNoRiscatto`. Il test delle chiavi accetta la chiave in più `coefficiente_superficie`.
- Task 4: il confronto classifica le differenze attese (affrancazione, oneri/riscatto entro 0,01 × superficie, `k_riscatto` comparti non in superficie) e segnala tutte le altre.
- Task 5: la mail all'ufficio (fuori repo) con le differenze per edificio, prodotta dall'output del confronto.
---

### Task 1: Formula PEEP (funzioni pure)

**Files:**
- Create: `src/includes/peep.php`
- Modify: `tests/bootstrap.php` (require `src/includes/peep.php` dopo `calcolo.php`)
- Test: `tests/PeepTest.php`

**Interfaces:**
- Consumes: `calcolaValoreVenale(float, float, float, float, bool): array{vmr, sconto_oneri, valore_unitario, valore_totale}` da `calcolo.php`.
- Produces:
  - costanti `PEEP_LIRE_PER_EURO = 1936.27`, `PEEP_PERCENTUALE_VALORE_VENALE = 0.75` (art. 37 DPR 380/2001), `PEEP_ABBATTIMENTO_VALORE = 0.60` (art. 31 c. 48 L. 448/1998), `PEEP_QUOTA_AFFRANCAZIONE = 0.5`
  - `peepValoreMq(float $valoreOmi, float $coeffDestinazione, float $coeffAbbattimento): float`
  - `peepRiscatto(float $valoreMq, float $superficie, float $millesimi, float $corrispettivoLireMq, float $indiceIstat): array{valore_area: float, quota_valore_area: float, oneri_concessione_mq_euro: float, oneri_concessione_euro: float, oneri_concessione_mq_rivalutato: float, oneri_concessione_rivalutato: float, oneri_concessione_quota: float, quota_riscatto_lorda: float, riscatto_netto: float}`
  - `peepAffrancazione(float $riscattoNetto, DateTimeImmutable $dataConvenzione, DateTimeImmutable $dataCalcolo, int $durata): array{data_convenzione: int, data_calcolo: int, giorni_differenza: float, differenza_in_anni: float, durata_convenzione: int, costo_riscatto: float, riscatto_abbattuto: float, coefficiente_riduzione: float, corrispettivo: float}`

- [ ] **Step 1: Scrivere i test**

Caso reale edificio 1 (output API legacy del 2026-12-09, validato dal maintainer):

```php
public function testValoreMqEdificio1(): void
{
    // OMI medio 1350, destinazione PEEP 0,30, abbattimento 1
    self::assertEqualsWithDelta(81.0, peepValoreMq(1350.0, 0.30, 1.0), 1e-9);
}

public function testRiscattoEdificio1(): void
{
    $r = peepRiscatto(81.0, 1360.0, 1000.0, 3314.15, 1.946);
    self::assertEqualsWithDelta(110160.0, $r['valore_area'], 1e-6);
    self::assertEqualsWithDelta(1.71, $r['oneri_concessione_mq_euro'], 1e-9);
    self::assertEqualsWithDelta(2327.80, $r['oneri_concessione_euro'], 1e-9);
    self::assertEqualsWithDelta(3.33, $r['oneri_concessione_mq_rivalutato'], 1e-9);
    self::assertEqualsWithDelta(4528.80, $r['oneri_concessione_quota'], 1e-6);
    self::assertEqualsWithDelta(110160.0, $r['quota_riscatto_lorda'], 1e-6);
    self::assertEqualsWithDelta(45043.20, $r['riscatto_netto'], 1e-6);
}

public function testAffrancazioneEdificio1(): void
{
    $tz = new DateTimeZone('Europe/Rome');
    $a = peepAffrancazione(45043.2, new DateTimeImmutable('1994-12-06', $tz),
        (new DateTimeImmutable('@1796804835'))->setTimezone($tz), 99);
    self::assertSame(786668400, $a['data_convenzione']);
    self::assertEqualsWithDelta(11691.0, $a['giorni_differenza'], 1e-9);
    self::assertEqualsWithDelta(0.676, $a['coefficiente_riduzione'], 1e-9);
    self::assertEqualsWithDelta(22521.6, $a['riscatto_abbattuto'], 1e-6);
    self::assertEqualsWithDelta(15235.04, $a['corrispettivo'], 1e-9);
}
```

Più:
- `testRiscattoNegativoVaAZero`: `peepRiscatto(1.0, 100.0, 1000.0, 50000.0, 2.0)['riscatto_netto'] === 0.0`.
- `testMillesimiScalanoLeQuote`: con 500 millesimi `quota_riscatto_lorda` e `oneri_concessione_quota` sono la metà (arrotondate a 2) di quelle a 1000.
- `testDurataZeroNonDivide` (Review Focus 2): `durata = 0` → `coefficiente_riduzione === 0.0`, `corrispettivo === 0.0`.
- `testConvenzioneAnno0195` (Review Focus 4): data `0195-03-04`, nessuna eccezione, `corrispettivo < 0` (comportamento legacy mantenuto).
- `testGiorniArrotondatiComeLegacy`: `giorni_differenza = round((ts_calcolo − ts_convenzione) / 86400)`; con calcolo alle 13:00 dello stesso giorno della convenzione + 10 giorni → 11 (stesso arrotondamento del legacy).

- [ ] **Step 2: Eseguire i test → FAIL** (`Call to undefined function peepValoreMq`)

- [ ] **Step 3: Implementare `src/includes/peep.php`**

Docblock come `calcolo.php` (formula, fonte normativa). `peepValoreMq` = `round(calcolaValoreVenale($valoreOmi, $cd, $ca, 1.0, false)['valore_unitario'], 2)`. `peepRiscatto` riproduce le espressioni e l'ordine degli arrotondamenti del legacy (spec, sezione Formula): `valore_area = valoreMq × superficie` (non arrotondato), `oneri_concessione_rivalutato = oneri_mq_rivalutato × superficie` (non arrotondato), `riscatto_netto = max(0, quota_lorda × 0.75 × 0.60 − oneri_quota)`. `peepAffrancazione` usa `getTimestamp()`; con `durata <= 0` coefficiente e corrispettivo 0.

- [ ] **Step 4: Eseguire PHPUnit e PHPStan → PASS**

- [ ] **Step 5: Commit** — `feat(peep): formula riscatto e affrancazione (funzioni pure)`

---

### Task 2: Risposta `calcolo` (contratto legacy)

**Files:**
- Modify: `src/includes/peep.php`
- Test: `tests/PeepTest.php`

**Interfaces:**
- Consumes: Task 1.
- Produces: `peepRispostaCalcolo(array $edificio, array $comparto, ?array $omi, ?float $indiceIstat, float $importoDiritti, DateTimeImmutable $dataCalcolo): array<string, mixed>`
  - `$edificio`: riga `peep_edifici`; `$comparto`: riga `peep_comparti`
  - `$omi`: `array{periodo: string, valore_base_omi: float, coefficiente_destinazione: float, coefficiente_abbattimento: float}` oppure `null` (foglio senza zona/OMI)
  - `$indiceIstat`: coefficiente del mese della convenzione, `null` se assente

- [ ] **Step 1: Scrivere i test**

- `testChiaviContrattoLegacy`: `array_keys()` della risposta (oggetto, non array esterno) è esattamente, in quest'ordine:
  `edificio, riscatto_su_1000_millesimi, affrancazione_su_1000_millesimi, diritto_superficie, k_riscatto, k_affrancazione, omi_semestre, superficie_area, valore_area_mq, valore_area, quota_riscatto_lorda_base, oneri_mq, quota_oneri_base, mese_rivalutazione, indice_istat, data_convenzione, giorni_differenza, differenza_anni, durata_convenzione, riduzione_anni_residui, importo_diritti, forced`;
  `riscatto_su_1000_millesimi`: `periodo_omi, superficie, valore_base_omi, coefficiente_destinazione, coefficiente_abbattimento, moltiplicatore_abbattimento, moltiplicatore_riduzione, valore_mq, riscatto_mq, valore_area, millesimi, quota_valore_area, oneri_concessione_mq_lire, oneri_concessione_mq_euro, oneri_concessione_euro, indice_istat, mese_rivalutazione, oneri_concessione_mq_rivalutato, oneri_concessione_rivalutato, oneri_concessione_quota, quota_riscatto_lorda, riscatto_netto`;
  `affrancazione_su_1000_millesimi`: chiavi di `peepAffrancazione`.
- `testValoriEdificio1`: con edificio `{superficie_area: 1360, foglio: 8, particella: 998, flag_k_riscatto_forzato: 0}`, comparto `{data_convenzione: '1994-12-06', corrispettivo: '3314.15', durata: 99, riscatto: 1}`, omi `{periodo: 'Semestre 2026/1', valore_base_omi: 1350, coeff dest 0.30, abb 1}`, istat 1.946, diritti 120, data `@1796804835`: `k_riscatto ≈ 45.0432`, `k_affrancazione ≈ 15.23504`, `quota_riscatto_lorda_base ≈ 110.16`, `quota_oneri_base ≈ 4.5288`, `oneri_mq ≈ 3.33`, `valore_area_mq ≈ 81`, `riscatto_mq ≈ 36.45`, `mese_rivalutazione === '12/1994'`, `data_convenzione === '06-12-1994'`, `riduzione_anni_residui ≈ 0.676`, `importo_diritti ≈ 120.0`, `diritto_superficie === 1`, `forced === 0`, `moltiplicatore_abbattimento` e `moltiplicatore_riduzione` = 1.
- `testIstatAssente`: `indiceIstat = null` → `indice_istat == 1`, `mese_rivalutazione === ''`.
- `testOmiAssente` (Review Focus 3): `omi = null` → `omi_semestre === ''`, `valore_area_mq == 0`, `k_riscatto == 0`, `k_affrancazione == 0`, nessuna eccezione.
- `testKMaiNegativi`: affrancazione negativa → `k_affrancazione === 0.0` (mentre `affrancazione_su_1000_millesimi.corrispettivo` resta negativo, come il legacy).

- [ ] **Step 2: Eseguire → FAIL**

- [ ] **Step 3: Implementare `peepRispostaCalcolo`**

Millesimi fissi 1000. `riscatto_mq = round(valore_mq × PEEP_ABBATTIMENTO_VALORE × PEEP_PERCENTUALE_VALORE_VENALE, 2)` (solo informativo). `k_* = max(0, valore / 1000)`, `quota_riscatto_lorda_base = quota_riscatto_lorda / 1000`, `quota_oneri_base = oneri_concessione_quota / 1000`. `mese_rivalutazione` = `mm/YYYY` del mese della convenzione se c'è l'indice, altrimenti `''`. `data_convenzione` top-level `d-m-Y`. `diritto_superficie = comparto.riscatto == 1 ? 1 : 0`; `forced = (int) flag_k_riscatto_forzato`. Data convenzione parsata in `Europe/Rome`.

- [ ] **Step 4: PHPUnit + PHPStan → PASS**

- [ ] **Step 5: Commit** — `feat(peep): risposta calcolo con contratto dell'API legacy`

---

### Task 3: Schema, accesso dati, `api_peep.php`, smoke test

**Files:**
- Create: `src/includes/omi_lookup.php`, `src/includes/peep_db.php`, `src/api_peep.php`
- Modify: `src/api_omi.php` (usa `omi_lookup.php`), `src/includes/config.php`, `phpstan.neon` (`PEEP_ENABLED` in `dynamicConstantNames`), `src/admin/backup.php`, `docker-compose.yml`, `.env.example`, `.github/scripts/smoke-test.sh`

**Interfaces:**
- Consumes: Task 2 (`peepRispostaCalcolo`), `valoreOmi()`, `Settings::get()`, `DB::query/queryOne/execute`.
- Produces:
  - `PEEP_ENABLED` (bool, da `getenv('PEEP_ENABLED')` con `FILTER_VALIDATE_BOOLEAN`, default false)
  - `omiRigaZona(string $zona, string $codTip, string $stato): ?array` — query + fallback esattamente come oggi in `api_omi.php` (punto 4)
  - `peepSchema(): void` — `CREATE TABLE IF NOT EXISTS` per `peep_comparti`, `peep_edifici`, `peep_indici_istat` (colonne della spec, utf8mb4, FK `peep_edifici.id_comparto` → `peep_comparti`)
  - `peepFogli(): list<string>`, `peepParticelle(int $foglio): list<string>` — ordine numerico
  - `peepEdificio(int $id): ?array`, `peepEdificioCatastale(int $foglio, int $particella): ?array` (`ORDER BY id_edificio LIMIT 1`)
  - `peepComparto(int $id): ?array`, `peepIndiceIstat(int $anno, int $mese): ?float`
  - `peepDatiOmi(int $foglio): ?array{periodo, valore_base_omi, coefficiente_destinazione, coefficiente_abbattimento}` — zona da `fogli_zone_omi`, destinazione `PEEP_ID_DESTINAZIONE`, abbattimento `PEEP_ID_ABBATTIMENTO` (non trovato → 1), `valoreOmi()` per il tipo della destinazione
  - `peepImportoDiritti(): float` — `PEEP_IMPORTO_DIRITTI`, virgola decimale accettata

- [ ] **Step 1: Smoke test (prima, deve fallire)**

In `smoke-test.sh` aggiungere `-e PEEP_ENABLED=true` al `docker run` dell'app e, **solo se** `docker exec smoke-app test -f /var/www/html/api_peep.php` (Review Focus 1):
- `api_peep.php?action=fogli` → 200, corpo `[]`
- `api_peep.php?action=calcolo&foglio=abc&particella=` → 404, corpo contiene `Edificio non trovato` (Review Focus 5)
- `api_peep.php?action=calcolo&id_edificio=-1` → 404
- `api_peep.php?action=xyz` → 400
- `api_omi.php?foglio=1&destinazione=B1` → 200, JSON valido (regressione dell'estrazione)

Altrimenti stampare `SKIP api_peep.php assente (immagine precedente al modulo)`.

- [ ] **Step 2: Build locale + smoke → FAIL** sui controlli PEEP

Run: `docker build -f docker/php/Dockerfile -t vv-smoke . && bash .github/scripts/smoke-test.sh vv-smoke`

- [ ] **Step 3: Implementare**

- `config.php`: costante `PEEP_ENABLED`. `docker-compose.yml` (servizio app): `PEEP_ENABLED: ${PEEP_ENABLED:-false}`. `.env.example`: sezione PEEP commentata (solo Montesilvano).
- `omi_lookup.php` + `api_omi.php`: spostare solo la query OMI; nessun'altra modifica all'output.
- `peep_db.php` con le funzioni sopra, prepared statements.
- `api_peep.php`: stessi header di `api_omi.php` (CORS `*`, GET, JSON); `PEEP_ENABLED` false → 404 `{"error":"Modulo PEEP non attivo"}`; poi `peepSchema()`; azioni `fogli`/`particelle` → `[{label, value}]`; `calcolo` → `id_edificio` (>0) oppure `foglio`+`particella` validati con `filter_var(..., FILTER_VALIDATE_INT)` (non validi → 404 come non trovato); edificio → comparto, `peepDatiOmi`, `peepIndiceIstat(anno, mese convenzione)`, `peepImportoDiritti()`, `new DateTimeImmutable('now', new DateTimeZone('Europe/Rome'))` → `json_encode([peepRispostaCalcolo(...)])`. Messaggi di errore identici al legacy (`Edificio non trovato`; `Azione non valida. Utilizzare action=fogli, action=particelle o action=calcolo`).
- `backup.php`: se `PEEP_ENABLED`, `peepSchema()` e aggiunta di `peep_comparti`, `peep_edifici`, `peep_indici_istat` a `$tables` (etichette "PEEP – Comparti/Edifici/Indici ISTAT").

- [ ] **Step 4: PHPUnit, PHPStan, build + smoke → PASS**; semgrep locale se disponibile, altrimenti in CI.

- [ ] **Step 5: Commit** — `feat(peep): api_peep.php con schema runtime e flag PEEP_ENABLED`

---

### Task 4: Import dati e confronto con il legacy

**Files:**
- Create: `.github/scripts/peep-confronto.php` (CLI, nessun dato)
- Fuori repo: `peep-import.sql` (cartella di lavoro locale)

**Interfaces:**
- Consumes: `api_peep.php` (Task 3), dump `aree_peep` (peep.sql), backup di produzione (`backup_valori_venali_2026-12-09_082128.sql`).
- Produces: `php .github/scripts/peep-confronto.php <base_legacy> <base_nuova>` → exit 0 se tutto coincide, 1 con l'elenco delle differenze.

- [ ] **Step 1: Generare `peep-import.sql`** dal dump: DDL di `peepSchema()` preceduto da `DROP TABLE IF EXISTS`, più i soli `INSERT` di `comparti`, `edifici`, `indici_istat` rinominati in `peep_*`. Niente altre tabelle. Controllo: 21 comparti, 32 edifici, 914 indici.

- [ ] **Step 2: Scrivere `peep-confronto.php`**: confronta `fogli` (stesse liste), per ogni foglio `particelle`, per ogni coppia `calcolo`; confronto ricorsivo chiave per chiave: chiave mancante = differenza; numeri (anche stringhe numeriche) con tolleranza 0,005; stringhe uguali; ignorare `affrancazione_su_1000_millesimi.data_calcolo`. Le due chiamate di ogni coppia in sequenza immediata. URL legacy: `https://servizi.comune.montesilvano.pe.it/api/peep.php`. Nell'output solo foglio/particella e nomi delle chiavi, nessun valore testuale (denominazioni, titoli).

- [ ] **Step 3: Ambiente locale**: `docker compose up -d --build` con `PEEP_ENABLED=true`, ripristino del backup di produzione e di `peep-import.sql` da Admin → Backup, impostazioni di default.

- [ ] **Step 4: Eseguire il confronto** → atteso exit 0. Ogni differenza va **riportata al maintainer** (anti-obiettivo della spec), non corretta di nascosto.

- [ ] **Step 5: Commit** dello script — `test(peep): confronto con l'API legacy`

---

### Task 5: Documentazione e PR

**Files:**
- Modify: `README.md` (sezione API PEEP: azioni, parametri, campi), `CHANGELOG.md` (sezione `Unreleased`: nuovo modulo opzionale, impatto zero se `PEEP_ENABLED` non impostato), `CLAUDE.md` (struttura file, formula PEEP, `PEEP_ENABLED`), `docs/superpowers/specs/2026-12-09-modulo-peep-design.md` (abbattimento di default 1, schema solo runtime: nessun `initdb/02_peep.sql`, fuso `Europe/Rome`)

- [ ] **Step 1**: aggiornare i documenti.
- [ ] **Step 2**: PHPUnit + PHPStan → PASS.
- [ ] **Step 3**: commit `docs(peep): API PEEP e modulo opzionale`; push del branch e PR (`gh pr create`), **senza merge** finché il maintainer non approva.

---

### Dopo il merge (manuale, maintainer)

1. Tag/rilascio come da CLAUDE.md, `PEEP_ENABLED=true` nell'env di produzione, import `peep-import.sql` da Admin → Backup.
2. `peep-confronto.php` contro la produzione nuova.
3. Instradare `api.comune…/peep.php` → `valorivenali…/api_peep.php` (nginx `location` o 301).
4. Prova dal simulatore form.io; poi spegnere `servizi…/peep/` e `servizi…/api/peep.php`.
5. Fase 2 (admin): piano separato.
