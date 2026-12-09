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
        PRIMARY KEY (`id_comparto`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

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
 * Valore OMI dell'area per il foglio, con la destinazione e l'abbattimento
 * configurati per il PEEP. null se il foglio non ha zona OMI, la destinazione
 * non esiste o la zona non ha valori.
 *
 * @return array{periodo: string, valore_base_omi: float, coefficiente_destinazione: float, coefficiente_abbattimento: float}|null
 */
function peepDatiOmi(int $foglio): ?array
{
    $zona = DB::queryOne('SELECT zona_omi FROM fogli_zone_omi WHERE foglio_catastale = ?', [(string) $foglio]);
    $destinazione = DB::queryOne(
        'SELECT * FROM omi_destinazione_urbanistica WHERE id_destinazione = ?',
        [(int) Settings::get('PEEP_ID_DESTINAZIONE', PEEP_DEFAULT_ID_DESTINAZIONE)]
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
