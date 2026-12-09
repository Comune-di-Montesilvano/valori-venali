# Modulo PEEP fase 2 (admin) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Gestione dei dati PEEP dall'area admin (comparti, edifici, coefficienti ISTAT, parametri) e cruscotto anomalie in dashboard, così l'ufficio non dipende più dal vecchio `/peep`.

**Architecture:** Logica pura (soglie anomalie, parsing CSV ISTAT, validazione dei form) in `src/includes/peep_admin.php`, testata. Accesso ai dati e scritture in `peep_db.php`; il calcolo di un edificio (oggi inline in `api_peep.php`) diventa `peepCalcolaEdificio()` e lo usano API e cruscotto. Pagine admin sul modello di `fogli_omi.php`.

**Tech Stack:** PHP 8.5, MariaDB 11, Bootstrap Italia, PHPUnit 12, PHPStan 8.

**Spec:** `docs/superpowers/specs/2026-12-09-modulo-peep-design.md` (sezione "Admin (fase 2)").

## Global Constraints

- Ogni pagina: `requireAuth()`; ogni POST: `verifyCsrf()` per primo; output con `htmlspecialchars`; query prepared.
- Con `PEEP_ENABLED=false`: pagine PEEP 404, nessuna voce di menu, nessuna sezione in dashboard/impostazioni, tabelle non create.
- Soglie del legacy: valore di controllo = (k_riscatto + max(0, k_affrancazione)) × 50 millesimi; anomalia se ≤ 0, < 1.000 €, > 6.000 €; gli edifici con `flag_k_riscatto_forzato = 1` non sono anomali.
- CSV ISTAT: `anno;mese;coefficiente`, intestazione opzionale, decimale con virgola o punto, sostituisce tutta la tabella in transazione, almeno una riga con coefficiente = 1.
- Importi mostrati con `formattaImporto()`, mai `number_format()` diretto.
- Nessun dato reale nel repo (fixture solo inventate).

## Review Focus

- Comparto eliminato con edifici collegati → errore leggibile, niente eccezione FK a schermo.
- CSV ISTAT malformato (mese 13, testo, righe duplicate, file vuoto, BOM, CRLF) → nessuna scrittura, errori per riga.
- Data convenzione scritta a mano non valida (31/02, 0195) → rifiutata dal form invece che salvata.
- Doppio invio del form di conferma import ISTAT (anteprima scaduta) → nessuna scrittura parziale.
- Pagine PEEP con modulo spento raggiunte direttamente → 404, non 500.

---

### Task 1: Funzioni pure dell'admin

**Files:** Create `src/includes/peep_admin.php`; Modify `tests/bootstrap.php`; Test `tests/PeepAdminTest.php`

**Interfaces — Produces:**
- `const PEEP_SOGLIA_MIN = 1000.0; const PEEP_SOGLIA_MAX = 6000.0; const PEEP_MILLESIMI_CONTROLLO = 50;`
- `peepValoreControllo(float $kRiscatto, float $kAffrancazione): float`
- `peepAnomalia(float $valoreControllo): ?string` → `'nullo'|'sotto_soglia'|'sopra_soglia'|null`
- `peepParseIstatCsv(string $csv): array{righe: list<array{anno:int, mese:int, indice:float}>, errori: list<string>}`
- `peepValidaComparto(array $post): array{dati: array<string,mixed>, errori: list<string>}`
- `peepValidaEdificio(array $post): array{dati: array<string,mixed>, errori: list<string>}`

- [ ] Test: valore controllo (k 45,04211 / 7,61733 → 2.632,97), anomalia ai bordi (0 → nullo, 999,99 → sotto, 1000 → null, 6000 → null, 6000,01 → sopra), affrancazione negativa ignorata.
- [ ] Test CSV: intestazione, `;` e `,` decimale, BOM, CRLF, mese 13, anno fuori 1900-2100, indice ≤ 0 o non numerico, duplicato anno/mese, nessuna riga = 1, vuoto → errori con numero di riga e `righe` vuoto se ci sono errori.
- [ ] Test validazione: comparto (descrizione obbligatoria, data `Y-m-d` valida o vuota → null, durata 0-99, corrispettivo ≥ 0 con virgola, riscatto 0/1, superficie intera ≥ 0); edificio (id_comparto > 0, foglio/particella interi > 0, superficie_area intera > 0, data agibilità valida o vuota, flag 0/1, denominazione ≤ 50).
- [ ] RED, implementa, GREEN, PHPStan, commit.

### Task 2: Strato dati

**Files:** Modify `src/includes/peep_db.php`, `src/api_peep.php`

**Interfaces — Consumes:** Task 1. **Produces:**
- `peepCalcolaEdificio(array $edificio, DateTimeImmutable $data): ?array` (risposta `calcolo`, null se il comparto non esiste) — `api_peep.php` la usa, output invariato.
- `peepComparti(): list<array>` (con `n_edifici`), `peepEdifici(?int $idComparto): list<array>` (con descrizione comparto).
- `peepSalvaComparto(?int $id, array $dati): int`, `peepEliminaComparto(int $id): bool` (false se ha edifici).
- `peepSalvaEdificio(?int $id, array $dati): int`, `peepEliminaEdificio(int $id): void`.
- `peepIndiciIstat(): list<array>` (più recenti prima), `peepIstatRiferimento(): ?array{anno:int, mese:int}` (riga = 1), `peepSostituisciIstat(list $righe): void` (transazione).
- `peepAnomalie(DateTimeImmutable $data): list<array>` (edificio, comparto, valore, tipo; esclusi i forzati), `peepDuplicatiCatastali(): list<array>`.

- [ ] Implementa; verifica con suite + PHPStan + confronto API locale identico prima/dopo (edificio 1). Commit.

### Task 3: Pagine comparti ed edifici + menu

**Files:** Create `src/admin/peep_comparti.php`, `src/admin/peep_edifici.php`, `src/admin/peep_nav.php` (schede PEEP); Modify `src/layout/header.php`

- [ ] Comparti: elenco (descrizione, ubicazione, data, durata, corrispettivo, n. edifici), form nuovo/modifica (`?id=`), elimina con `confirm()` e messaggio se ha edifici.
- [ ] Edifici: filtro per comparto, elenco con valore per 50 millesimi e badge anomalia/forzato, form nuovo/modifica, elimina con conferma.
- [ ] Menu "🏘 PEEP" solo con `PEEP_ENABLED`. Pagine: `if (!PEEP_ENABLED) { http_response_code(404); exit; }` dopo `requireAuth()`; `peepSchema()`.
- [ ] Verifica a mano in locale (crea, modifica, elimina, errori di validazione). Commit.

### Task 4: Coefficienti ISTAT

**Files:** Create `src/admin/peep_istat.php`

- [ ] Riferimento attuale (mese = 1) o avviso se manca; ultimi 24 mesi; upload CSV (≤ 1 MB) → anteprima (righe, intervallo, riferimento) salvata in sessione con token → "Conferma sostituzione" → `peepSostituisciIstat()`; anteprima assente o token diverso → nessuna scrittura.
- [ ] Verifica a mano con CSV valido e malformato. Commit.

### Task 5: Parametri e cruscotto

**Files:** Modify `src/admin/impostazioni.php`, `src/admin/dashboard.php`

- [ ] Impostazioni: sezione PEEP (select destinazione da `omi_destinazione_urbanistica`, select abbattimento da `omi_abbattimenti` + "Nessuno", diritti) salvata in `settings`.
- [ ] Dashboard: card PEEP con riferimento ISTAT (o avviso), tabella anomalie (edificio, comparto, foglio/part., valore 50 millesimi, causa probabile), duplicati catastali; link alla modifica.
- [ ] Verifica a mano: edificio 23 compare, i 5 forzati no. Commit.

### Task 6: Smoke, documentazione

**Files:** Modify `.github/scripts/smoke-test.sh`, `CHANGELOG.md`, `CLAUDE.md`, `README.md`

- [ ] Smoke (solo se esiste `admin/peep_edifici.php`): login admin, le 3 pagine PEEP + dashboard 200 senza "Fatal"/"Warning".
- [ ] CHANGELOG `[Unreleased]`, CLAUDE.md (struttura + tabelle `peep_*`), README. Suite, PHPStan, semgrep, smoke. Commit.
