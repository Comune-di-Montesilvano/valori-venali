# Changelog

Modifiche rilevanti per chi installa o aggiorna l'applicativo. Ogni versione indica cosa cambia e **l'impatto dell'aggiornamento**. Formato [Keep a Changelog](https://keepachangelog.com/it/1.1.0/), versioni [Semantic Versioning](https://semver.org/lang/it/). L'elenco completo delle PR è in ogni [GitHub Release](https://github.com/Comune-di-Montesilvano/valori-venali/releases).

<!-- Prima di creare un tag vX.Y.Z aggiungere qui la sezione "## [vX.Y.Z] - AAAA-MM-GG":
     release.yml si ferma se manca e la usa come note della GitHub Release. -->

## [v3.4.1] - 2026-12-15

### Manutenzione

- Aggiornate le dipendenze JavaScript dell'immagine (lockfile npm), solo versioni pubblicate da almeno 7 giorni.
- Ogni release e ogni ricostruzione automatica dell'immagine viene ora provata con test end-to-end nel browser (login, import CSV OMI a pezzi, calcolatore, API) prima di essere pubblicata.
- **Impatto dell'aggiornamento**: nessuno su calcoli, dati e configurazione.

## [v3.4.0] - 2026-12-10

### Novità

- Modulo PEEP, nuovi controlli in **PEEP → Edifici**: comparti in diritto di superficie con corrispettivo fuori da 500-30.000 lire/mq (probabile errore di battitura, es. 7,05 invece di 7.050) e comparti con superficie minore della somma delle aree dei loro edifici. Il controllo sul totale per 50 millesimi non li rilevava quando il totale restava in soglia.
- **Impatto dell'aggiornamento**: nessuno sui calcoli; compaiono nuove segnalazioni finché i dati non vengono corretti.

## [v3.3.0] - 2026-12-10

### Novità

- Modulo PEEP: nuovo campo **Zona PRG (destinazione urbanistica)** nella scheda del comparto. Su indicazione dell'ufficio (10/12/2026) il valore dell'area è quello del terreno edificabile "puro" della zona, cioè lo stesso del calcolatore pubblico per il foglio dell'edificio e la zona PRG del comparto (periodo OMI più recente, senza stato conservativo né oneri di adattamento); poi si applicano la riduzione del 25% e il 60%, una sola volta.
- I comparti senza zona PRG usano provvisoriamente la destinazione PEEP di **Impostazioni** (come finora) e compaiono tra le segnalazioni in **PEEP → Edifici**; l'elenco dei comparti mostra la colonna "Zona PRG".
- La colonna `id_destinazione` di `peep_comparti` viene aggiunta in automatico al primo accesso, anche dopo il ripristino di un backup precedente.

### Impatto dell'aggiornamento

- Nessun cambiamento finché l'ufficio non indica la zona PRG dei comparti.
- Dopo, il riscatto e l'affrancazione dei comparti aggiornati **aumentano** in genere, perché il coefficiente della zona edificabile (0,40-0,50) è più alto di quello "Aree PEEP" (0,30) e anche la tipologia OMI può cambiare. Esempio, foglio 6 particella 1218 con zona C2: valore dell'area da 75,00 a 101,25 €/mq.

## [v3.2.1] - 2026-12-10

### Correzioni

- Modulo PEEP: il salvataggio di comparti ed edifici dava errore 500. L'immagine base è passata a PHP 8.6 (`php:8.6-apache`), che non include più l'estensione `mbstring` usata per controllare la lunghezza dei testi. Il controllo ora non la richiede; un testo con codifica non valida viene segnalato nel form invece di dare errore. Lo smoke test salva un comparto con lettere accentate, così un problema simile blocca la release.
- **Impatto dell'aggiornamento**: nessuno sui calcoli; ripristina la modifica di comparti ed edifici.

## [v3.2.0] - 2026-12-10

### Correzioni del calcolo PEEP (indicazioni dell'ufficio del 10/12/2026)

- **Affrancazione**: non si applica più il coefficiente 0,5 del DM 151/2020 art. 1 c. 3 (CRVs), superato dalle modifiche del DL 21/2022. Si applica invece la **vetustà trentennale** del modello di convenzione regionale: per le convenzioni in diritto di superficie di 99 anni, oltre 30 anni dalla convenzione si considerano sempre 30 anni, cioè il coefficiente resta (99 − 30)/99.
- **Impatto dell'aggiornamento**: l'affrancazione mostrata dal simulatore e richiesta dal servizio online **circa raddoppia** rispetto a v3.0.0-v3.1.1, e per le convenzioni con più di 30 anni è un po' più alta di quella del vecchio software. Esempio, foglio 8 particella 998 per 1000 millesimi: 7.617,33 € → 15.696,49 € (vecchio software: 15.235,04 €). Il riscatto non cambia.

### Novità

- Modulo PEEP: aggiornamento mensile dei coefficienti ISTAT direttamente dal form in **PEEP → Coefficienti ISTAT**. Si inseriscono mese, anno e indice FOI (senza tabacchi, da rivaluta.istat.it) del nuovo mese e di quello di riferimento attuale; dopo un riepilogo con la variazione, tutti i coefficienti vengono riportati al nuovo mese. L'indice dell'ultimo mese inserito viene ricordato, quindi dal mese successivo basta un solo numero. L'import CSV resta tra le opzioni avanzate.

## [v3.1.1] - 2026-12-09

### Correzioni

- Modulo PEEP: le segnalazioni (edifici anomali, comparti senza coefficiente ISTAT, duplicati catastali) sono in cima a **PEEP → Edifici**, dove lavora l'ufficio; in Dashboard resta solo il numero di segnalazioni con il link.
- Modulo PEEP, piccole correzioni:
  - salvare un comparto o un edificio eliminato da un'altra pagina ora dà errore invece di "salvato";
  - eliminare un elemento inesistente dice "non trovato" invece di "ha edifici collegati";
  - import ISTAT: una prima riga con un errore di battitura nell'anno (`2O24`) viene segnalata invece di essere scartata come intestazione; accettati i campi tra virgolette;
  - parametri PEEP: dopo un errore il form ripropone i valori inseriti; diritti al massimo con 2 decimali; avviso se la destinazione impostata non esiste più;
  - API: `k_riscatto`/`k_affrancazione` a 5 decimali senza residui di virgola mobile, `valore_area` al centesimo, `foglio=08` accettato come 8, `riduzione_anni_residui` = 0 con data di convenzione non valida.

## [v3.1.0] - 2026-12-09

### Impatto dell'aggiornamento

- Ripristino del backup, importazione OMI e coefficienti ISTAT accettano file più grandi del limite del reverse proxy (1 MB in produzione): il browser invia il file a pezzi da 512 KB. Senza JavaScript l'upload resta quello di prima.
- Nessun impatto se `PEEP_ENABLED` non è impostato. Con il modulo attivo compaiono la voce di menu **PEEP**, la sezione dei parametri in Impostazioni e i controlli PEEP in Dashboard; nessuna modifica ai dati.

### Novità

- Gestione delle aree PEEP dall'area admin, al posto del vecchio `/peep`: comparti ed edifici (nuovo, modifica, eliminazione con validazione), coefficienti ISTAT (import CSV con anteprima e conferma, scarico nello stesso formato), parametri (destinazione, abbattimento, diritti di istruttoria).
- Cruscotto in Dashboard: mese di riferimento ISTAT, edifici con corrispettivo nullo o fuori dalla soglia 1.000-6.000 € per 50 millesimi con la causa probabile, duplicati catastali. Gli edifici già verificati si escludono con il flag "forzato", come nel vecchio programma.

## [v3.0.0] - 2026-12-09

### Impatto dell'aggiornamento

- Calcolatore e `api_omi.php`: gli importi che cadono esattamente sul mezzo centesimo ora sono arrotondati per eccesso, come nel calcolo decimale (es. 29,295 → 29,30; prima 29,29). Differenze di al massimo 0,01 €/m² sul valore unitario e di 0,01 € sul totale mostrato.
- Con `PEEP_ENABLED=true` (solo Montesilvano) vengono create le tabelle `peep_*`; i dati si caricano da Admin → Backup → Ripristino.

### Correzioni

- Arrotondamento degli importi: da PHP 8.4 `round()` e `number_format()` lavorano sul valore binario e arrotondavano per difetto alcuni mezzi centesimi (65,1 × 0,45 = 29,29 invece di 29,30). Nuove funzioni `arrotondaImporto()` / `formattaImporto()` in `calcolo.php`.

### Novità

- Modulo PEEP opzionale: `api_peep.php` per il simulatore di riscatto e affrancazione delle aree PEEP del sito, al posto del software su `servizi.comune.montesilvano.pe.it`. Rispetto al vecchio calcolo applica il coefficiente 0,5 del DM MEF 151/2020 art. 1 c. 3 per le convenzioni in diritto di superficie, non rende mai negativa l'affrancazione delle convenzioni scadute, non arrotonda gli oneri a metà calcolo e non addebita il riscatto ai comparti già in proprietà.

## [v2.6.0] - 2026-11-02

### Impatto dell'aggiornamento

- **API JSON (`api_omi.php`)**: il valore OMI medio non è più arrotondato all'intero, come già nel calcolatore. Esempio: `VALORE_BASE_OMI` da 1273 a 1272,5, `VALORE` da 186,70 a 186,62 €/m². Cambia solo per le zone configurate sul valore medio, con min+max dispari. Chi integra l'API deve aspettarsi differenze di pochi centesimi.
- Nessuna modifica al database né al `.env` obbligatoria. Il calcolatore web dà gli stessi risultati della v2.5.0.

### Novità

- API: parametro opzionale `oneri_adattamento=1` (deduzione del 5%, come nel calcolatore) e campo `ONERI_ADATTAMENTO` nella risposta. API documentata nel README.
- Verifica della firma dell'immagine all'avvio dello stack: `VERIFY_IMAGES=true` nel `.env` (default spento). Se la firma non è valida l'app non parte.
- GitHub Release con SBOM e attestazioni firmate (provenance SLSA e SBOM) verificabili offline.

### Correzioni

- Import CSV OMI: un'intestazione senza anno salvava un periodo vuoto, ora "Sconosciuto".
- Calcolatore e API usano la stessa formula (`src/includes/calcolo.php`): prima l'API ne aveva una copia con risultati diversi.

### Sicurezza e qualità

- Test automatici (PHPUnit) della formula e del parser CSV, anche con input casuali; analisi statica PHPStan livello 8.
- Analisi di sicurezza del codice con Semgrep su ogni modifica; escaping esplicito dei valori in pagina.

## [v2.5.0] - 2026-10-28

### Impatto dell'aggiornamento

- Il container gira come utente non privilegiato (`www-data`) con filesystem in sola lettura: usare il `docker-compose.yml` aggiornato (porta interna sempre 80). Eventuali file scritti fuori da `uploads/` non sono più possibili.
- Nessuna modifica al database.

### Correzioni

- Compatibilità PHP 8.5: niente più avvisi di deprecazione (parametri OMI, import CSV); gli errori PHP non vengono più mostrati agli utenti.
- Impostazioni: protezione CSRF sul form e upload di logo/favicon limitato a immagini valide.

### Sicurezza

- Immagini firmate (cosign) con provenance e SBOM, ricostruite automaticamente quando escono patch di sicurezza.
