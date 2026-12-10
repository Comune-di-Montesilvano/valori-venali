# Modulo PEEP — design

Data: 2026-12-09 · Stato: approvato (con correzioni del 2026-12-09)

## Intento

Dismettere il software legacy PEEP su `servizi.comune.montesilvano.pe.it`
(`/peep/` + `/api/peep.php`) portandone in valori-venali **l'unica parte usata**:
l'API che il simulatore form.io del sito istituzionale interroga per calcolare
il corrispettivo di riscatto del diritto di superficie e di affrancazione dei
vincoli convenzionali sulle aree PEEP.

Perché qui e non in un progetto a sé: il calcolo PEEP parte dal valore venale
dell'area (OMI × 0,2 × coefficiente destinazione × abbattimento), cioè dalla
formula che vive già in `src/includes/calcolo.php`. Oggi il legacy la richiama
via HTTP (`api_omi.php`) e ne ricalcola una parte per conto suo: due copie
della stessa formula. Dati pubblici (catasto, convenzioni), nessuna PII,
stesso profilo di sicurezza dell'app.

## Obiettivi

1. `api_peep.php` in valori-venali con **contratto identico** a
   `servizi…/api/peep.php` (`action=fogli|particelle|calcolo`), così il form
   form.io non cambia.
2. **Stessi risultati** del legacy, salvo le correzioni normative decise
   (sezione "Correzioni rispetto al legacy"), verificati da un confronto su
   tutti gli edifici in cui ogni differenza è spiegata da una correzione.
3. Gli uffici mantengono comparti, edifici, coefficienti ISTAT e parametri
   dall'admin di valori-venali, senza SQL.
4. Il legacy `/peep/` e `/api/peep.php` vengono spenti.

## Non-obiettivi

- Flusso pratiche di `peep/calcolo/richieste.php` (soggetti, PIN via email,
  allegati, avvisi pagoPA, provvedimento): **mai usato**, non si porta.
- `api/webhhook_peep.php` e `api/scuole.php`: fuori ambito (il maintainer li
  gestisce altrove o li abbandona).
- Modifiche al form form.io.
- Revisione normativa della formula: si replica quella attuale.

## Anti-obiettivi (fallimento anche se "funziona")

- Un qualunque scostamento dei corrispettivi rispetto al legacy non deciso
  esplicitamente dal maintainer.
- Cambiare i risultati del calcolatore valori venali o di `api_omi.php`.
- Introdurre dati personali nel DB o dati del Comune nel repo (pubblico).
- Rompere la produzione: il compose su master deve funzionare con `:latest`
  attuale e con la prossima (vedi CLAUDE.md).

## Contesto: come funziona oggi

```
form.io (sito) ─► api.comune… (nginx :20001, proxy) ─► servizi…/api/peep.php
                                                         └ calcolo_riscatto() ─HTTP─► valorivenali…/api_omi.php
uffici ─► servizi…/peep/ (CRUD comparti/edifici, cruscotto anomalie)
indici ISTAT ─► aggiornati a mano via SQL
```

Il form chiama:

| Chiamata | Usa dalla risposta |
|---|---|
| `peep.php?action=fogli` | `[{label, value}]` |
| `peep.php?action=particelle&foglio=F` | `[{label, value}]` |
| `peep.php?action=calcolo&foglio=F&particella=P` | `result[0]`: `k_riscatto`, `k_affrancazione`, `omi_semestre`, `superficie_area`, `valore_area`, `quota_riscatto_lorda_base`, `quota_oneri_base`, `data_convenzione`, `durata_convenzione`, `riduzione_anni_residui`, `importo_diritti` |

Il form moltiplica `k_*` per i millesimi di ogni subalterno, arrotonda a 2
decimali, somma i diritti e genera la causale pagoPA. Tutto il resto è lato
form.io.

## Formula legacy (base; vedi correzioni sotto)

Per un edificio (calcolo su 1000 millesimi, `data_calcolo` = oggi):

```
zona            = fogli_zone_omi[edificio.foglio]
omi             = valori_omi più recente per (zona, Cod_Tip, Stato) della destinazione PEEP
                  (fallback api_omi: primo valore della zona per Periodo DESC, Compr_max DESC)
base            = valoreOmi(omi, tipo valore della destinazione)          -- medio NON arrotondato
valore_mq       = round(base × 0,2 × coeff_destinazione × coeff_abbattimento, 2)
valore_area     = valore_mq × superficie_area
quota_lorda     = round(valore_mq × superficie_area × 1000/1000, 2)
coeff_istat     = indici_istat[anno, mese di comparto.data_convenzione]   -- 1 se assente
oneri_mq_riv    = round(comparto.corrispettivo × coeff_istat / 1936,27, 2)
oneri_quota     = round(oneri_mq_riv × superficie_area × 1000/1000, 2)
riscatto_netto  = max(0, quota_lorda × 0,75 × 0,60 − oneri_quota)
giorni          = round((data_calcolo − data_convenzione) in giorni)
anni            = giorni / 365
coeff_riduzione = round((durata − anni) / durata, 3)
affrancazione   = round(riscatto_netto × 0,5 × (durata − anni) / durata, 2)
k_riscatto      = max(0, riscatto_netto / 1000)
k_affrancazione = max(0, affrancazione / 1000)
```

0,75 (`PERCENTUALE_VALORE_VENALE`, art. 37 DPR 380/2001) e 0,60
(`ABBATTIMENTO_VALORE`, art. 31 c. 48 L. 448/1998) oggi sono **fissi nel
codice** legacy anche se presenti come parametri: diventano costanti con nome
e fonte normativa in commento. 0,5 e 1936,27 (lire/euro) idem.

In produzione: destinazione `id 111 "Aree PEEP (Concesse in diritto di
superficie)"` (coeff. 0,30, Cod_Tip 20, NORMALE, medio); abbattimento = quello
che `api_omi.php` applica oggi senza `id_abbattimento`, cioè il setting
`OMI_ID_COEFFICIENTE_ABBATTIMENTO`.


## Correzioni rispetto al legacy (decise dal maintainer il 2026-12-09)

Verificate sui testi vigenti (Normattiva: DM MEF 28/09/2020 n. 151; L. 448/1998
art. 31, testo in vigore dal 21-5-2022). Il risultato del legacy **non** è il
riferimento dove contraddice la norma:

1. ~~**CRVs** (DM 151/2020 art. 1 c. 3): × 0,5 per diritto di superficie 60-99
   anni.~~ **Ritirata il 10/12/2026** su indicazione dell'ufficio: il c. 3 si
   riferiva alla metodologia precedente (calcolo sui mc) ed è superato dalle
   modifiche all'art. 31 (DL 21/2022, L. 51/2022). Applicata in v3.0.0-v3.1.1.
1-bis. **Vetustà trentennale** (art. 6 del modello di convenzione regionale,
   indicazione dell'ufficio del 10/12/2026): per le convenzioni in diritto di
   superficie di 99 anni, oltre 30 anni dalla convenzione l'ATC vale sempre 30,
   quindi il coefficiente (99 − ATC)/99 non scende sotto 69/99. Convenzione
   scaduta (ATC ≥ durata): affrancazione 0.
2. **ATC limitato alla durata** (DM 151/2020 art. 1 c. 2, "fino alla durata
   massima della convenzione"): ATC = min(anni trascorsi, durata), quindi
   affrancazione ≥ 0. Il legacy la rende negativa.
3. **Arrotondamento solo alla fine**: gli oneri rivalutati per la quota si
   calcolano senza arrotondare prima il valore al mq (il campo
   `oneri_concessione_mq_rivalutato` resta arrotondato solo per la visualizzazione).
4. **Comparti non in diritto di superficie** (`riscatto = 0`): `k_riscatto = 0`
   (il form lo addebiterebbe). Il corrispettivo c. 48 resta la base dell'affrancazione.
5. **×0,75** (riduzione 25% art. 37 c. 1 secondo periodo DPR 327/2001, per
   "interventi di riforma economico-sociale"): **confermata** dall'ufficio il
   10/12/2026 (Cc.48 = 60% × 75% × valore venale, una sola volta sul valore
   del terreno edificabile); il riferimento corretto è DPR **327**/2001 (il
   parametro legacy cita il 380).
6. Tetti 5.000/10.000 €: non più vigenti (DL 21/2022), nessuna azione.
7. **Valore dell'area = terreno edificabile "puro"** (ufficio, 10/12/2026): non
   la destinazione "Aree PEEP" (0,30, già un valore per edificazione PEEP: la
   riduzione si sarebbe applicata due volte), ma il valore del calcolatore
   pubblico per il foglio dell'edificio e la **zona PRG del comparto**
   (`peep_comparti.id_destinazione`, v3.3.0). Zona NULL → destinazione PEEP di
   Impostazioni (provvisoria) + segnalazione nei controlli.

Il confronto con il legacy deve mostrare differenze solo su affrancazione (1, 2),
oneri/riscatto per arrotondamento (3) e `k_riscatto` dei comparti non in
superficie (4).

## Approcci considerati

| | Approccio | Pro | Contro |
|---|---|---|---|
| **A** ✔ | Modulo in valori-venali: API + admin (comparti, edifici, ISTAT, parametri, anomalie) | una formula, gli uffici restano autonomi, legacy spento del tutto, eredita CI/sicurezza | 4-5 pagine admin in più |
| B | Modulo in valori-venali: solo API, dati via SQL | rapido | ogni modifica a edifici/ISTAT passa dallo sviluppatore; si perde il cruscotto anomalie |
| C | Progetto separato | isolamento | duplica CI e baseline sicurezza per ~300 righe di logica; la formula OMI resta remota |

Scelta: **A, in due fasi** (proposta di Claude, da confermare con
l'approvazione di questo documento). Fase 1 = API + dati + confronto + cutover;
fase 2 = admin. Tra le fasi i dati si mantengono come oggi (SQL).

## Design

### Attivazione

Modulo specifico di Montesilvano, mentre valori-venali è riusabile da altri
Comuni (publiccode): **spento di default**. Variabile d'ambiente
`PEEP_ENABLED` (costante in `config.php`, default `false`). Spento: endpoint
404, voci admin nascoste, tabelle non create. Il compose non richiede
modifiche: una variabile ignota non rompe `:latest` attuale.

### Dati

Tabelle nuove con prefisso `peep_`, schema in `initdb/02_peep.sql` per le
installazioni nuove e creato a runtime (`CREATE TABLE IF NOT EXISTS`, come
`Settings::createTable`) per il DB di produzione esistente, solo se
`PEEP_ENABLED`.

- `peep_comparti` — da `comparti`: id, descrizione, lotto, ubicazione,
  costruttore, data_convenzione, notaio, repertorio, raccolta, superficie,
  corrispettivo (lire/mq), durata, riscatto (0/1).
- `peep_edifici` — da `edifici`: id, id_comparto (FK), denominazione, foglio,
  particella, superficie_area, data_agibilita, protocollo, titoli_edilizi,
  flag_k_riscatto_forzato.
- `peep_indici_istat` — da `indici_istat`: (anno, mese) PK, indice =
  coefficiente di rivalutazione già pronto (formato attuale, riga del mese più
  recente = 1). Si mantiene il formato con cui lavora chi lo aggiorna oggi.
- Impostazioni nella tabella `settings` esistente: `PEEP_ID_DESTINAZIONE`
  (default 111), `PEEP_ID_ABBATTIMENTO` (default: valore corrente di
  `OMI_ID_COEFFICIENTE_ABBATTIMENTO`), `PEEP_IMPORTO_DIRITTI` (120,00).

Charset utf8mb4 (il legacy è latin1: conversione in import). Le tabelle
`peep_*` entrano nell'elenco di `admin/backup.php`.

**Migrazione dati**: script one-shot fuori dal repo che estrae dal dump
`aree_peep` le sole tre tabelle, le converte allo schema nuovo e produce un
`.sql` da caricare con il ripristino di `admin/backup.php`. I dati non vanno
nel repo (contengono nomi di persone fisiche tra costruttori e notai).
`db_destinazioni`, `db_stati`, `pratiche*`, `soggetti_pratiche`,
`immobili_pratiche`, `documenti_richiesti`, `portal_admin`, `db_parametri`
non si migrano.

Anomalie note nei dati, **da decidere dal maintainer** (non corrette dal
codice): comparto 15 `data_convenzione = 0195-03-04` (probabile 1995),
comparto 21 `corrispettivo = 0`.

### Calcolo

`src/includes/peep.php`, funzioni pure testate (nessun DB):
`peepValoreMq(...)`, `peepRiscatto(...)`, `peepAffrancazione(..., DateTimeImmutable $dataCalcolo)`.
Il valore OMI arriva da `valoreOmi()` / `calcolaValoreVenale()` già esistenti;
la lettura DB (zona, riga OMI con lo stesso fallback di `api_omi.php`,
coefficienti, ISTAT) sta in una funzione di accesso separata riusata da API e
admin. `api_omi.php` non cambia comportamento; se serve, la sua lettura
OMI viene estratta in una funzione condivisa senza modificarne l'output.

### API

`src/api_peep.php`, solo GET, `Access-Control-Allow-Origin: *`,
`Content-Type: application/json`, prepared statements.

- `fogli` → `SELECT DISTINCT foglio … ORDER BY foglio` → `[{label, value}]`
- `particelle&foglio=` → idem per particella
- `calcolo&foglio=&particella=` (oppure `id_edificio=`) → array di **un**
  elemento con **tutte le chiavi della risposta legacy** (anche quelle che il
  form non usa: `edificio`, `riscatto_su_1000_millesimi`,
  `affrancazione_su_1000_millesimi`, `diritto_superficie`, `forced`, …),
  stessi nomi, stessi formati (`data_convenzione` `d-m-Y`). Edifici con stesso
  foglio/particella: primo per `id_edificio`. Non trovato → 404
  `{"error":"Edificio non trovato"}`. Azione ignota → 400 con lo stesso
  messaggio.
- Foglio/particella validati come interi.

### Admin (fase 2)

Tutte con `requireAuth()`, `verifyCsrf()`, output con escape.

- **Comparti PEEP**: elenco + modifica/nuovo.
- **Edifici PEEP**: elenco per comparto, modifica/nuovo, flag "valore anomalo
  forzato"; eliminazione con conferma.
- **Indici ISTAT**: tabella + import CSV (`anno;mese;coefficiente`) che
  sostituisce tutto in transazione, con anteprima e controllo che esista una
  riga = 1.
- **Parametri PEEP** in `impostazioni.php`: destinazione, abbattimento,
  diritti.
- **Cruscotto anomalie** nella dashboard: edifici con corrispettivo nullo,
  < 1.000 € o > 6.000 € per 50 millesimi (non forzati), duplicati catastali,
  avviso se ISTAT non ha la riga = 1. Stesse soglie del legacy.

### Cutover

1. Rilascio con `PEEP_ENABLED=true` in produzione, dati importati.
2. Confronto (sotto) eseguito contro la produzione.
3. Instradamento: nel proxy nginx di `api.comune…` una
   `location = /peep.php` verso `https://valorivenali…/api_peep.php`
   (preserva la query string). Alternativa equivalente: redirect 301 da
   `servizi…/api/peep.php`. Scelta operativa del maintainer al momento del
   cutover.
4. Verifica dal simulatore form.io.
5. Spegnimento `servizi…/peep/` e `servizi…/api/peep.php` (pagina "spostato",
   come già fatto per `valori_aree.php`).

## Verifica

- **Unit test** (PHPUnit, `tests/`): formula con casi a mano dal legacy,
  inclusi riscatto negativo → 0, ISTAT assente → 1, affrancazione con
  convenzione scaduta (0: corretto rispetto al legacy, che la rendeva negativa), arrotondamenti;
  input casuali a seme fisso come per `calcolo.php`.
- **Confronto con il legacy**: script (in `.github/scripts/` o `tests/`,
  non nel runtime) che per ogni edificio chiama
  `servizi…/api/peep.php?action=calcolo&id_edificio=N` e il nuovo endpoint
  **lo stesso giorno** (l'affrancazione dipende dalla data) e confronta i
  campi numerici con tolleranza 0,005. I fixture eventualmente salvati
  contengono solo id e numeri, niente nomi.
- PHPStan livello 8, smoke test esteso a `api_peep.php` (con modulo spento →
  404).

## Sicurezza

- Nessuna PII. API pubblica in sola lettura come `api_omi.php`.
- Fuori ambito ma raccomandato finché il legacy resta online: `exit` dopo
  `header('location: login.php')` in `peep/session.php` e query parametrizzata
  in `peep/login.php` (bypass autenticazione e SQL injection).

## Lasciato al builder

- Nomi esatti di funzioni e file admin, layout delle pagine (stile delle
  pagine admin esistenti).
- Se condividere la lettura OMI con `api_omi.php` estraendo una funzione o
  duplicando la sola query (mai la formula).
- Formato di input del CSV ISTAT oltre ai tre campi.
- Aggiornamento di README, `docs`/API reference, `publiccode.yml`,
  `CHANGELOG.md` (sezione per il tag), CLAUDE.md.

## Note di implementazione (fase 1)

- Schema solo a runtime (`peepSchema()`): nessun `initdb/02_peep.sql`, una sola definizione delle tabelle.
- Abbattimento PEEP di default: nessuno (coefficiente 1), come risulta oggi dall'API in produzione.
- Date in `Europe/Rome`, come il legacy (`strtotime`/`time()` sul server italiano).
- Importi arrotondati con `arrotondaImporto() (calcolo.php)` (pre-arrotondamento a 9 decimali): `round()` di PHP ≥ 8.4 sbaglia il mezzo centesimo (65,1 × 0,45 → 29,29).
- Confronto con il legacy del 2026-12-09 (dati di produzione): 32 edifici, nessuna differenza oltre alle correzioni decise.
