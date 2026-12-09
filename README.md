# 🏗️ Valori Venali Aree Fabbricabili
![Test](https://github.com/Comune-di-Montesilvano/valori-venali/actions/workflows/test.yml/badge.svg)
[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/Comune-di-Montesilvano/valori-venali/badge)](https://scorecard.dev/viewer/?uri=github.com/Comune-di-Montesilvano/valori-venali)
[![OpenSSF Best Practices](https://www.bestpractices.dev/projects/16193/badge)](https://www.bestpractices.dev/projects/16193)

Applicativo web per il calcolo della **Stima dei Valori Venali delle Aree Fabbricabili**, basato sui valori OMI (Osservatorio del Mercato Immobiliare) dell'Agenzia delle Entrate.

## Stack Tecnologico

| Layer | Tecnologia |
|-------|-----------|
| Frontend | Bootstrap Italia v2 (self-hosted, nessun CDN) |
| Backend | PHP 8.5 |
| Web Server | Apache 2.4 |
| Database | MariaDB 11 |
| Container | Docker Compose |
| Registry | GitHub Container Registry (GHCR) |

## 🚀 Avvio Rapido

### Sviluppo (build locale)

```bash
# 1. Clona il repository
git clone https://github.com/mirkochipdotcom/valori-venali.git
cd Valori.Venali

# 2. Configura l'ambiente
cp .env.example .env
# Modifica .env con i dati del tuo Comune

# 3. Avvia i container
docker compose up -d --build

# 4. Apri il browser
open http://localhost:8080
```

### Produzione (immagine prebuilt)

L'immagine PHP/Apache è pubblicata su GHCR a ogni release (`v*`); `:latest` viene ricostruita in automatico solo quando serve (aggiornamenti Dependabot mergiati, patch di sicurezza Debian, CVE con fix), mai con modifiche non rilasciate. Ogni immagine è scansionata con Trivy, provata con uno smoke test e firmata (cosign keyless + attestazioni SLSA/SBOM): prima del deploy si può verificare con `.github/scripts/verify-image.sh <tag>`. Per usarla in produzione, nel `docker-compose.yml` sostituisci il blocco `build:` del servizio `app` con:

```yaml
image: ghcr.io/comune-di-montesilvano/valori-venali:latest
```

Poi:

```bash
docker compose up -d
```

## 📋 Configurazione `.env`

| Variabile | Descrizione | Default |
|-----------|-------------|---------|
| `DB_PASS` | Password MariaDB | `changeme123` |
| `APP_ADMIN_USER` | Username amministratore | `admin` |
| `APP_ADMIN_PASS` | Password amministratore | `changeme123` |
| `APP_SECRET` | Chiave sessioni (≥ 32 char) | — |
| `COMUNE_NOME` | Nome ente nell'header | `Comune di ...` |
| `APP_PORT` | Porta HTTP esposta | `8080` |
| `PEEP_ENABLED` | Modulo PEEP (`api_peep.php`), solo Montesilvano | `false` |

> ⚠️ **Cambia sempre** `DB_PASS`, `APP_ADMIN_PASS` e `APP_SECRET` prima di andare in produzione.

## 🗂️ Struttura

```
├── docker-compose.yml
├── .env                    # Segreti locali (gitignored)
├── .env.example            # Template
├── docker/
│   ├── php/Dockerfile      # PHP 8.5 + Apache (pubblicato su GHCR)
│   └── db/Dockerfile       # MariaDB 11 con initdb embedded
├── initdb/01_schema.sql    # Schema + seed DB (copiato nell'immagine db)
└── src/                    # Document root Apache
    ├── index.php            # Calcolo stima (pagina pubblica)
    ├── login.php
    ├── logout.php
    ├── includes/            # Config, DB PDO, Auth
    ├── layout/              # Header/Footer Bootstrap Italia
    └── admin/               # Area amministrativa
        ├── dashboard.php
        ├── importa_omi.php
        ├── parametri_omi.php
        ├── coefficienti_abbattimento.php
        └── fogli_omi.php
```

## 📐 Formula di Calcolo

```
Valore Venale = Superficie (mq) × Valore OMI (€/mq) × Coefficiente Destinazione × Coefficiente Abbattimento
```

## 📂 Import Dati OMI

I valori OMI si importano tramite l'area admin (`/admin/importa_omi.php`) caricando il file CSV esportato dal **Portale Sister** dell'Agenzia delle Entrate.

Formato atteso:
```
- 2° Semestre - 2024
Zona;Cod_Tip;Descr_Tipologia;Stato;Compr_min;Compr_max
...
```

## 🔌 API JSON

`GET /api_omi.php` restituisce il valore venale unitario (€/m²) di un foglio catastale, calcolato con la stessa formula del calcolatore (`src/includes/calcolo.php`) sull'ultimo periodo OMI disponibile. Sola lettura, nessuna autenticazione, CORS aperto.

| Parametro | Obbligatorio | Descrizione |
|-----------|--------------|-------------|
| `foglio` | sì | Foglio catastale (mappato su una zona OMI in Admin → Fogli OMI) |
| `destinazione` | sì, oppure `id_destinazione` | Zona urbanistica PRG (es. `B1`) |
| `id_destinazione` | in alternativa | ID della destinazione urbanistica |
| `id_abbattimento` | no | ID del coefficiente di stato conservativo; default da impostazioni |
| `oneri_adattamento` | no | `1` = deduzione del 5% per oneri di adattamento |

Esempio: `/api_omi.php?foglio=10&destinazione=B1`

```json
{
  "PERIODO": "2025-2", "VALORE": 186.62, "VALORE_RISCATTO": 186.62,
  "ZONA_OMI": "B1", "DESTINAZIONE_URBANISTICA": "B1", "VALORE_BASE_OMI": 1272.5,
  "COEFFICIENTE_DESTINAZIONE": 0.7333, "COEFFICIENTE_ABBATTIMENTO": 1,
  "MOLTIPLICATORE_ABBATTIMENTO": 1, "MOLTIPLICATORE_RIDUZIONE": 1,
  "ONERI_ADATTAMENTO": false
}
```

`VALORE` = VMR (20% del valore OMI) × coeff. destinazione × coeff. abbattimento [− 5%]; `VALORE_RISCATTO` = `VALORE` × moltiplicatori configurati. Errori: `{"error": "..."}` (HTTP 400 se manca `foglio`); `0` se non ci sono valori OMI per la zona. Da v2.6.0 il valore OMI medio non è più arrotondato all'intero.

### API PEEP (modulo opzionale)

Con `PEEP_ENABLED=true` è attiva `GET /api_peep.php`, usata dal simulatore del sito istituzionale per il corrispettivo di **trasformazione del diritto di superficie** (L. 448/1998 art. 31 c. 48) e di **rimozione dei vincoli** (c. 49-bis, DM MEF 151/2020) sulle aree PEEP. Sostituisce `servizi…/api/peep.php` con lo stesso formato di risposta. Spenta: HTTP 404.

| Chiamata | Risposta |
|----------|----------|
| `?action=fogli` | `[{"label": "8", "value": "8"}, …]` fogli con edifici PEEP |
| `?action=particelle&foglio=8` | particelle del foglio, stesso formato |
| `?action=calcolo&foglio=8&particella=998` (oppure `&id_edificio=N`) | array di un oggetto con il calcolo su 1000 millesimi |

Campi principali di `calcolo`: `k_riscatto` e `k_affrancazione` (€ per millesimo: il simulatore li moltiplica per i millesimi del subalterno), `importo_diritti`, `diritto_superficie`, il dettaglio (`omi_semestre`, `valore_area_mq`, `quota_riscatto_lorda_base`, `quota_oneri_base`, `indice_istat`, `data_convenzione`, `riduzione_anni_residui`…) e gli oggetti `riscatto_su_1000_millesimi` / `affrancazione_su_1000_millesimi`. Errori: 404 `Edificio non trovato`, 400 `Azione non valida…`.

Formula (`src/includes/peep.php`):

```
valore area   = valore venale €/mq (destinazione PEEP, PEEP_ID_DESTINAZIONE) × superficie area
Cc.48         = valore area × 0,75 × 0,60 − oneri di concessione (lire/mq ÷ 1936,27) rivalutati ISTAT
CRV           = Cc.48 × 0,5 × (durata − anni trascorsi) / durata      anni trascorsi ≤ durata
CRVs          = CRV × 0,5   se diritto di superficie con durata 60-99 anni
```

Dati: tabelle `peep_comparti`, `peep_edifici`, `peep_indici_istat` (create all'avvio del modulo, incluse nel backup admin), gestite da Admin → **PEEP** (comparti, edifici, import CSV dei coefficienti ISTAT `anno;mese;coefficiente`). La Dashboard segnala gli edifici con corrispettivo nullo o fuori soglia (1.000-6.000 € per 50 millesimi, esclusi quelli marcati "forzato") e i duplicati catastali. Impostazioni: `PEEP_ID_DESTINAZIONE` (default 111), `PEEP_ID_ABBATTIMENTO` (default nessuno), `PEEP_IMPORTO_DIRITTI` (default 120).

## 🐳 Comandi Docker Utili

```bash
# Vedere i log
docker compose logs -f

# Accedere al DB
docker compose exec db mariadb -u vvenali -pchangeme123 valori_venali

# Ricostruire dopo modifiche al Dockerfile
docker compose up -d --build

# Aggiornare l'immagine da GHCR (produzione)
docker compose pull && docker compose up -d

# Stop e rimozione volumi
docker compose down -v
```

## 📜 Riferimenti Normativi

- **D.L. 504/1992** — Determinazione valore venale aree edificabili ai fini ICI/IMU
- **OMI** — Osservatorio del Mercato Immobiliare, Agenzia delle Entrate

## 📜 Licenza

Questo progetto è distribuito sotto licenza **European Union Public Licence v. 1.2 (EUPL-1.2)**. Consulta il file [LICENSE](LICENSE) per i dettagli.
