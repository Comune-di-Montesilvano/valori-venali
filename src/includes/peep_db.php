<?php
/**
 * Modulo PEEP: schema e accesso ai dati (comparti, edifici, coefficienti ISTAT,
 * valore OMI dell'area). La formula sta in peep.php (funzioni pure).
 *
 * Le tabelle si creano a runtime, solo con PEEP_ENABLED: il DB di produzione
 * esiste già e initdb/ gira solo su un volume vuoto.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/calcolo.php';
require_once __DIR__ . '/omi_lookup.php';
require_once __DIR__ . '/peep.php';
require_once __DIR__ . '/peep_admin.php';

/** Destinazione urbanistica "Aree PEEP (Concesse in diritto di superficie)" */
const PEEP_DEFAULT_ID_DESTINAZIONE = 111;
/** Nessun coefficiente di abbattimento (id inesistente → 1), come oggi in produzione */
const PEEP_DEFAULT_ID_ABBATTIMENTO = 0;
const PEEP_DEFAULT_IMPORTO_DIRITTI = '120';

/** Tabelle del modulo con etichetta (backup admin) */
const PEEP_TABELLE = [
    'peep_comparti'     => 'PEEP – Comparti',
    'peep_edifici'      => 'PEEP – Edifici',
    'peep_indici_istat' => 'PEEP – Coefficienti ISTAT',
];

function peepSchema(): void
{
    // una SELECT invece di tre DDL a ogni richiesta dell'API (i CREATE prendono lock sui metadati)
    $presenti = DB::queryOne(
        "SELECT (SELECT COUNT(*) FROM information_schema.tables
                  WHERE table_schema = DATABASE() AND table_name IN ('peep_comparti', 'peep_edifici', 'peep_indici_istat')) AS tabelle,
                (SELECT COUNT(*) FROM information_schema.columns
                  WHERE table_schema = DATABASE() AND table_name = 'peep_comparti' AND column_name = 'id_destinazione') AS zona"
    );
    if ((int) ($presenti['tabelle'] ?? 0) === 3 && (int) ($presenti['zona'] ?? 0) === 1) {
        return;
    }

    DB::execute("CREATE TABLE IF NOT EXISTS `peep_comparti` (
        `id_comparto`      INT          NOT NULL AUTO_INCREMENT,
        `descrizione`      VARCHAR(250) NOT NULL DEFAULT '',
        `lotto`            VARCHAR(250) NOT NULL DEFAULT '',
        `ubicazione`       VARCHAR(250) NOT NULL DEFAULT '',
        `costruttore`      VARCHAR(250) NOT NULL DEFAULT '',
        `data_convenzione` DATE         NULL,
        `notaio`           VARCHAR(100) NOT NULL DEFAULT '',
        `repertorio`       VARCHAR(100) NOT NULL DEFAULT '',
        `raccolta`         VARCHAR(100) NOT NULL DEFAULT '',
        `superficie`       DECIMAL(20,0) NOT NULL DEFAULT 0,
        `corrispettivo`    DECIMAL(20,2) NOT NULL DEFAULT 0 COMMENT 'Lire/mq',
        `durata`           INT          NOT NULL DEFAULT 0 COMMENT 'Anni',
        `riscatto`         TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = in diritto di superficie',
        `id_destinazione`  INT          NULL COMMENT 'Zona PRG (omi_destinazione_urbanistica); NULL = destinazione PEEP di Impostazioni',
        PRIMARY KEY (`id_comparto`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // DB creati prima della v3.3.0 (o ripristinati da un backup precedente)
    DB::execute("ALTER TABLE `peep_comparti` ADD COLUMN IF NOT EXISTS `id_destinazione` INT NULL
        COMMENT 'Zona PRG (omi_destinazione_urbanistica); NULL = destinazione PEEP di Impostazioni' AFTER `riscatto`");

    DB::execute("CREATE TABLE IF NOT EXISTS `peep_edifici` (
        `id_edificio`             INT         NOT NULL AUTO_INCREMENT,
        `id_comparto`             INT         NOT NULL,
        `denominazione`           VARCHAR(50) NOT NULL DEFAULT '',
        `foglio`                  INT         NOT NULL DEFAULT 0,
        `particella`              INT         NOT NULL DEFAULT 0,
        `superficie_area`         INT         NOT NULL DEFAULT 0 COMMENT 'mq',
        `data_agibilita`          DATE        NULL,
        `protocollo`              VARCHAR(50) NOT NULL DEFAULT '',
        `titoli_edilizi`          TEXT        NULL,
        `flag_k_riscatto_forzato` TINYINT(1)  NOT NULL DEFAULT 0,
        PRIMARY KEY (`id_edificio`),
        KEY `idx_catastale` (`foglio`, `particella`),
        CONSTRAINT `fk_peep_edifici_comparto` FOREIGN KEY (`id_comparto`) REFERENCES `peep_comparti` (`id_comparto`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    DB::execute("CREATE TABLE IF NOT EXISTS `peep_indici_istat` (
        `anno`   INT           NOT NULL,
        `mese`   INT           NOT NULL,
        `indice` DECIMAL(20,6) NOT NULL COMMENT 'Coefficiente di rivalutazione all''ultimo mese disponibile (= 1)',
        PRIMARY KEY (`anno`, `mese`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/** @return list<string> */
function peepFogli(): array
{
    $righe = DB::query('SELECT DISTINCT foglio FROM peep_edifici ORDER BY foglio');

    return array_map(static fn (array $r): string => (string) $r['foglio'], $righe);
}

/** @return list<string> */
function peepParticelle(int $foglio): array
{
    $righe = DB::query('SELECT DISTINCT particella FROM peep_edifici WHERE foglio = ? ORDER BY particella', [$foglio]);

    return array_map(static fn (array $r): string => (string) $r['particella'], $righe);
}

/** @return array<string, mixed>|null */
function peepEdificio(int $id): ?array
{
    return DB::queryOne('SELECT * FROM peep_edifici WHERE id_edificio = ?', [$id]);
}

/**
 * Edificio per foglio e particella; se più edifici condividono i dati
 * catastali (duplicati da bonificare) vale il primo inserito, come nel legacy.
 *
 * @return array<string, mixed>|null
 */
function peepEdificioCatastale(int $foglio, int $particella): ?array
{
    return DB::queryOne(
        'SELECT * FROM peep_edifici WHERE foglio = ? AND particella = ? ORDER BY id_edificio LIMIT 1',
        [$foglio, $particella]
    );
}

/** @return array<string, mixed>|null */
function peepComparto(int $id): ?array
{
    return DB::queryOne('SELECT * FROM peep_comparti WHERE id_comparto = ?', [$id]);
}

function peepIndiceIstat(int $anno, int $mese): ?float
{
    $riga = DB::queryOne('SELECT indice FROM peep_indici_istat WHERE anno = ? AND mese = ?', [$anno, $mese]);

    return $riga === null ? null : (float) $riga['indice'];
}

/**
 * Valore OMI dell'area per il foglio, come nel calcolatore pubblico: valore del
 * terreno edificabile "puro" della zona PRG del comparto (ufficio, 10/12/2026).
 * Senza zona PRG vale la destinazione PEEP di Impostazioni (provvisoria).
 * null se il foglio non ha zona OMI, la destinazione non esiste o la zona non ha valori.
 *
 * @return array{periodo: string, valore_base_omi: float, coefficiente_destinazione: float, coefficiente_abbattimento: float}|null
 */
function peepDatiOmi(int $foglio, ?int $idDestinazione = null): ?array
{
    $zona = DB::queryOne('SELECT zona_omi FROM fogli_zone_omi WHERE foglio_catastale = ?', [(string) $foglio]);
    $destinazione = DB::queryOne(
        'SELECT * FROM omi_destinazione_urbanistica WHERE id_destinazione = ?',
        [$idDestinazione ?? (int) Settings::get('PEEP_ID_DESTINAZIONE', PEEP_DEFAULT_ID_DESTINAZIONE)]
    );
    if ($zona === null || $destinazione === null) {
        return null;
    }

    $riga = omiRigaZona((string) $zona['zona_omi'], $destinazione['Cod_Tip'], $destinazione['Stato']);
    $valore = $riga === null ? null : valoreOmi($riga, (int) $destinazione['Valore']);
    if ($riga === null || $valore === null) {
        return null;
    }

    $abbattimento = DB::queryOne(
        'SELECT valore FROM omi_abbattimenti WHERE id_coefficiente = ?',
        [(int) Settings::get('PEEP_ID_ABBATTIMENTO', PEEP_DEFAULT_ID_ABBATTIMENTO)]
    );

    return [
        'periodo'                   => (string) $riga['Periodo'],
        'valore_base_omi'           => $valore,
        'coefficiente_destinazione' => (float) $destinazione['coefficiente_destinazione'],
        'coefficiente_abbattimento' => $abbattimento === null ? 1.0 : (float) $abbattimento['valore'],
    ];
}

/** Diritti di istruttoria (€), accetta la virgola decimale ("120,00") */
function peepImportoDiritti(): float
{
    return parseSuperficie((string) Settings::get('PEEP_IMPORTO_DIRITTI', PEEP_DEFAULT_IMPORTO_DIRITTI));
}

/**
 * Risposta `calcolo` dell'API per un edificio alla data indicata; null se il
 * comparto non esiste. Usata da api_peep.php e dal cruscotto anomalie.
 *
 * @param array<string, mixed> $edificio
 * @return array<string, mixed>|null
 */
function peepCalcolaEdificio(array $edificio, DateTimeImmutable $data): ?array
{
    $comparto = peepComparto((int) $edificio['id_comparto']);
    if ($comparto === null) {
        return null;
    }

    $dataConvenzione = peepDataConvenzione($comparto['data_convenzione']);
    $indiceIstat = $dataConvenzione === null
        ? null
        : peepIndiceIstat((int) $dataConvenzione->format('Y'), (int) $dataConvenzione->format('n'));

    return peepRispostaCalcolo(
        $edificio,
        $comparto,
        peepDatiOmi(
            (int) $edificio['foglio'],
            $comparto['id_destinazione'] === null ? null : (int) $comparto['id_destinazione']
        ),
        $indiceIstat,
        peepImportoDiritti(),
        $data
    );
}

// ── Admin: elenchi ───────────────────────────────────────────────────────

/** @return list<array<string, mixed>> zone PRG del calcolatore (id, nome, coefficiente) */
function peepDestinazioni(): array
{
    return DB::query('SELECT id_destinazione, destinazione, coefficiente_destinazione FROM omi_destinazione_urbanistica ORDER BY destinazione');
}

/** @return list<int> */
function peepIdDestinazioni(): array
{
    return array_map(static fn (array $d): int => (int) $d['id_destinazione'], peepDestinazioni());
}

/** @return list<array<string, mixed>> comparti con il numero di edifici */
function peepComparti(): array
{
    return DB::query(
        'SELECT c.*, d.destinazione AS zona_prg, COUNT(e.id_edificio) AS n_edifici,
                SUM(e.superficie_area) AS superficie_edifici
           FROM peep_comparti c
           LEFT JOIN omi_destinazione_urbanistica d ON d.id_destinazione = c.id_destinazione
           LEFT JOIN peep_edifici e ON e.id_comparto = c.id_comparto
          GROUP BY c.id_comparto
          ORDER BY c.descrizione, c.id_comparto'
    );
}

/** @return list<array<string, mixed>> edifici (di un comparto o tutti) con la descrizione del comparto */
function peepEdifici(?int $idComparto = null): array
{
    $sql = 'SELECT e.*, c.descrizione AS comparto
              FROM peep_edifici e
              JOIN peep_comparti c ON c.id_comparto = e.id_comparto';

    return $idComparto === null
        ? DB::query("$sql ORDER BY e.foglio, e.particella, e.id_edificio")
        : DB::query("$sql WHERE e.id_comparto = ? ORDER BY e.foglio, e.particella, e.id_edificio", [$idComparto]);
}

// ── Admin: scritture ─────────────────────────────────────────────────────

const PEEP_CAMPI_COMPARTO = ['descrizione', 'lotto', 'ubicazione', 'costruttore', 'data_convenzione', 'notaio',
    'repertorio', 'raccolta', 'superficie', 'corrispettivo', 'durata', 'riscatto', 'id_destinazione'];
const PEEP_CAMPI_EDIFICIO = ['id_comparto', 'denominazione', 'foglio', 'particella', 'superficie_area',
    'data_agibilita', 'protocollo', 'titoli_edilizi', 'flag_k_riscatto_forzato'];

/**
 * INSERT (id null) o UPDATE dei soli campi ammessi; restituisce l'id.
 *
 * @param list<string>         $campi
 * @param array<string, mixed> $dati  già validati (peepValida*)
 */
function peepSalva(string $tabella, string $chiave, array $campi, ?int $id, array $dati): int
{
    $valori = array_map(static fn (string $c): mixed => $dati[$c] ?? null, $campi);

    if ($id === null) {
        $colonne = implode(', ', array_map(static fn (string $c): string => "`$c`", $campi));
        $segnaposto = implode(', ', array_fill(0, count($campi), '?'));
        DB::execute("INSERT INTO `$tabella` ($colonne) VALUES ($segnaposto)", $valori);

        return (int) DB::lastInsertId();
    }

    $assegnazioni = implode(', ', array_map(static fn (string $c): string => "`$c` = ?", $campi));
    DB::execute("UPDATE `$tabella` SET $assegnazioni WHERE `$chiave` = ?", [...$valori, $id]);

    return $id;
}

/** @param array<string, mixed> $dati */
function peepSalvaComparto(?int $id, array $dati): int
{
    return peepSalva('peep_comparti', 'id_comparto', PEEP_CAMPI_COMPARTO, $id, $dati);
}

/** @param array<string, mixed> $dati */
function peepSalvaEdificio(?int $id, array $dati): int
{
    return peepSalva('peep_edifici', 'id_edificio', PEEP_CAMPI_EDIFICIO, $id, $dati);
}

/** false se il comparto ha ancora edifici collegati */
function peepEliminaComparto(int $id): bool
{
    $collegati = DB::queryOne('SELECT COUNT(*) AS n FROM peep_edifici WHERE id_comparto = ?', [$id]);
    if ((int) ($collegati['n'] ?? 0) > 0) {
        return false;
    }
    DB::execute('DELETE FROM peep_comparti WHERE id_comparto = ?', [$id]);

    return true;
}

function peepEliminaEdificio(int $id): void
{
    DB::execute('DELETE FROM peep_edifici WHERE id_edificio = ?', [$id]);
}

// ── Admin: coefficienti ISTAT ────────────────────────────────────────────

/** @return list<array<string, mixed>> più recenti prima */
function peepIndiciIstat(int $limite = 24): array
{
    return DB::query('SELECT anno, mese, indice FROM peep_indici_istat ORDER BY anno DESC, mese DESC LIMIT ' . max(1, $limite));
}

function peepIndiciIstatTotale(): int
{
    return (int) (DB::queryOne('SELECT COUNT(*) AS n FROM peep_indici_istat')['n'] ?? 0);
}

/**
 * Mese di riferimento dei coefficienti (riga = 1), null se manca
 *
 * @return array{anno: int, mese: int}|null
 */
function peepIstatRiferimento(): ?array
{
    $riga = DB::queryOne('SELECT anno, mese FROM peep_indici_istat WHERE indice = 1 ORDER BY anno DESC, mese DESC LIMIT 1');

    return $riga === null ? null : ['anno' => (int) $riga['anno'], 'mese' => (int) $riga['mese']];
}

/**
 * Sostituisce tutti i coefficienti in una transazione.
 *
 * @param list<array{anno: int, mese: int, indice: float}> $righe
 */
function peepSostituisciIstat(array $righe): void
{
    $pdo = DB::get();
    $pdo->beginTransaction();
    try {
        $pdo->exec('DELETE FROM peep_indici_istat');
        $stmt = $pdo->prepare('INSERT INTO peep_indici_istat (anno, mese, indice) VALUES (?, ?, ?)');
        foreach ($righe as $r) {
            $stmt->execute([$r['anno'], $r['mese'], $r['indice']]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

// ── Admin: cruscotto anomalie ────────────────────────────────────────────

/**
 * Edifici non forzati con valore di controllo fuori soglia (come il legacy).
 *
 * @return list<array{edificio: array<string, mixed>, calcolo: array<string, mixed>|null, valore: float, tipo: string}>
 */
function peepAnomalie(DateTimeImmutable $data): array
{
    $anomalie = [];
    foreach (peepEdifici() as $edificio) {
        if ((int) $edificio['flag_k_riscatto_forzato'] === 1) {
            continue;
        }
        $calcolo = peepCalcolaEdificio($edificio, $data);
        $valore = $calcolo === null
            ? 0.0
            : peepValoreControllo((float) $calcolo['k_riscatto'], (float) $calcolo['k_affrancazione']);
        $tipo = peepAnomalia($valore);
        if ($tipo !== null) {
            $anomalie[] = ['edificio' => $edificio, 'calcolo' => $calcolo, 'valore' => $valore, 'tipo' => $tipo];
        }
    }

    return $anomalie;
}

/**
 * Comparti senza coefficiente ISTAT per il mese della convenzione
 *
 * @return list<string>
 */
function peepCompartiSenzaIstat(): array
{
    $righe = array_map(
        static fn (array $r): array => ['anno' => (int) $r['anno'], 'mese' => (int) $r['mese'], 'indice' => (float) $r['indice']],
        DB::query('SELECT anno, mese, indice FROM peep_indici_istat')
    );

    return peepMesiConvenzioneMancanti($righe, peepComparti());
}

/** @return list<array<string, mixed>> foglio, particella, id degli edifici con gli stessi dati catastali */
function peepDuplicatiCatastali(): array
{
    return DB::query(
        'SELECT foglio, particella, GROUP_CONCAT(id_edificio ORDER BY id_edificio) AS edifici
           FROM peep_edifici
          GROUP BY foglio, particella
         HAVING COUNT(*) > 1
          ORDER BY foglio, particella'
    );
}

/**
 * Tutti i controlli del modulo (pannello in PEEP → Edifici, conteggio in dashboard)
 *
 * @return array{anomalie: list<array{edificio: array<string, mixed>, calcolo: array<string, mixed>|null, valore: float, tipo: string}>, duplicati: list<array<string, mixed>>, istat: array{anno: int, mese: int}|null, senza_istat: list<string>, senza_zona: list<string>, comparti: list<string>}
 */
function peepControlli(DateTimeImmutable $data): array
{
    $comparti = peepComparti();

    return [
        'anomalie'    => peepAnomalie($data),
        'duplicati'   => peepDuplicatiCatastali(),
        'istat'       => peepIstatRiferimento(),
        'senza_istat' => peepCompartiSenzaIstat(),
        'senza_zona'  => peepCompartiSenzaZona($comparti, peepIdDestinazioni()),
        'comparti'    => peepAnomalieComparti($comparti),
    ];
}

/** @param array{anomalie: list<mixed>, duplicati: list<mixed>, istat: array{anno: int, mese: int}|null, senza_istat: list<string>, senza_zona: list<string>, comparti: list<string>} $controlli */
function peepNumeroSegnalazioni(array $controlli): int
{
    return count($controlli['anomalie']) + count($controlli['duplicati']) + count($controlli['senza_istat'])
        + count($controlli['senza_zona']) + count($controlli['comparti']) + ($controlli['istat'] === null ? 1 : 0);
}
