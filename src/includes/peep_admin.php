<?php
/**
 * Modulo PEEP, area admin: funzioni pure (soglie del cruscotto anomalie,
 * parsing del CSV dei coefficienti ISTAT, validazione dei form). Niente DB:
 * le scritture stanno in peep_db.php.
 */

/** Soglie del controllo di plausibilità del legacy (€ per 50 millesimi) */
const PEEP_SOGLIA_MIN = 1000.0;
const PEEP_SOGLIA_MAX = 6000.0;
const PEEP_MILLESIMI_CONTROLLO = 50;

const PEEP_ANNO_MIN = 1900;
const PEEP_ANNO_MAX = 2100;

/** Riscatto + affrancazione per 50 millesimi; l'affrancazione negativa non conta */
function peepValoreControllo(float $kRiscatto, float $kAffrancazione): float
{
    return ($kRiscatto + max(0.0, $kAffrancazione)) * PEEP_MILLESIMI_CONTROLLO;
}

/** 'nullo' | 'sotto_soglia' | 'sopra_soglia', null se nella norma */
function peepAnomalia(float $valoreControllo): ?string
{
    return match (true) {
        $valoreControllo <= 0               => 'nullo',
        $valoreControllo < PEEP_SOGLIA_MIN  => 'sotto_soglia',
        $valoreControllo > PEEP_SOGLIA_MAX  => 'sopra_soglia',
        default                             => null,
    };
}

/** Numero decimale con virgola o punto ("5800,50"), null se non numerico */
function peepNumero(mixed $valore): ?float
{
    if (!is_string($valore) && !is_int($valore) && !is_float($valore)) {
        return null;
    }
    $testo = str_replace(',', '.', trim((string) $valore));

    return preg_match('/^-?\d+(\.\d+)?$/', $testo) === 1 ? (float) $testo : null;
}

/** Intero senza decimali né segni spuri, null altrimenti */
function peepIntero(mixed $valore): ?int
{
    if (!is_string($valore) && !is_int($valore)) {
        return null;
    }
    $testo = trim((string) $valore);

    return preg_match('/^-?\d+$/', $testo) === 1 ? (int) $testo : null;
}

/** Testo da POST (null se non stringa) */
function peepTesto(mixed $valore): ?string
{
    return is_string($valore) ? trim($valore) : null;
}

/**
 * Data `Y-m-d` esistente nel calendario e con anno plausibile. Vuota → null
 * senza errore; non valida → false.
 */
function peepDataForm(mixed $valore): string|null|false
{
    $testo = peepTesto($valore);
    if ($testo === null) {
        return false;
    }
    if ($testo === '') {
        return null;
    }
    $data = DateTimeImmutable::createFromFormat('!Y-m-d', $testo);
    if ($data === false || $data->format('Y-m-d') !== $testo) {
        return false;
    }
    $anno = (int) $data->format('Y');

    return $anno >= PEEP_ANNO_MIN && $anno <= PEEP_ANNO_MAX ? $testo : false;
}

/**
 * CSV dei coefficienti ISTAT: `anno;mese;coefficiente`, intestazione
 * opzionale, decimale con virgola o punto. Con anche un solo errore non
 * restituisce righe: l'import sostituisce tutta la tabella.
 *
 * @return array{righe: list<array{anno: int, mese: int, indice: float}>, errori: list<string>}
 */
function peepParseIstatCsv(string $csv): array
{
    $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
    $righe = [];
    $errori = [];
    $visti = [];
    $riferimento = false;

    foreach (preg_split('/\r\n|\r|\n/', $csv) ?: [] as $i => $linea) {
        $numero = $i + 1;
        if (trim($linea) === '') {
            continue;
        }
        $campi = array_map('trim', explode(';', $linea));
        if ($i === 0 && peepIntero($campi[0]) === null) {
            continue; // intestazione
        }
        if (count($campi) !== 3) {
            $errori[] = "Riga $numero: servono 3 colonne (anno;mese;coefficiente).";
            continue;
        }
        $anno = peepIntero($campi[0]);
        $mese = peepIntero($campi[1]);
        $indice = peepNumero($campi[2]);
        if ($anno === null || $anno < PEEP_ANNO_MIN || $anno > PEEP_ANNO_MAX) {
            $errori[] = "Riga $numero: anno non valido.";
            continue;
        }
        if ($mese === null || $mese < 1 || $mese > 12) {
            $errori[] = "Riga $numero: mese non valido.";
            continue;
        }
        if ($indice === null || $indice <= 0) {
            $errori[] = "Riga $numero: coefficiente non valido.";
            continue;
        }
        $chiave = sprintf('%04d-%02d', $anno, $mese);
        if (isset($visti[$chiave])) {
            $errori[] = "Riga $numero: $chiave già presente alla riga {$visti[$chiave]}.";
            continue;
        }
        $visti[$chiave] = $numero;
        $riferimento = $riferimento || abs($indice - 1.0) < 1e-9;
        $righe[] = ['anno' => $anno, 'mese' => $mese, 'indice' => $indice];
    }

    if ($righe === [] && $errori === []) {
        $errori[] = 'Il file non contiene nessuna riga di dati.';
    } elseif ($errori === [] && !$riferimento) {
        $errori[] = 'Manca il mese di riferimento (coefficiente 1).';
    }

    return ['righe' => $errori === [] ? $righe : [], 'errori' => $errori];
}

/**
 * @param array<string, mixed> $post
 * @return array{dati: array<string, mixed>, errori: list<string>}
 */
function peepValidaComparto(array $post): array
{
    $errori = [];
    $dati = [];

    foreach (['descrizione' => 250, 'lotto' => 250, 'ubicazione' => 250, 'costruttore' => 250,
              'notaio' => 100, 'repertorio' => 100, 'raccolta' => 100] as $campo => $max) {
        $testo = peepTesto($post[$campo] ?? '');
        if ($testo === null || mb_strlen($testo) > $max) {
            $errori[] = "Campo $campo non valido (massimo $max caratteri).";
            $testo = '';
        }
        $dati[$campo] = $testo;
    }
    if ($dati['descrizione'] === '') {
        $errori[] = 'La descrizione è obbligatoria.';
    }

    $data = peepDataForm($post['data_convenzione'] ?? '');
    if ($data === false) {
        $errori[] = 'Data della convenzione non valida (aaaa-mm-gg, anno dal 1900).';
    }
    $dati['data_convenzione'] = $data === false ? null : $data;

    $superficie = peepIntero($post['superficie'] ?? '0');
    if ($superficie === null || $superficie < 0) {
        $errori[] = 'Superficie del comparto non valida (mq interi).';
    }
    $dati['superficie'] = $superficie ?? 0;

    $corrispettivo = peepNumero($post['corrispettivo'] ?? '0');
    if ($corrispettivo === null || $corrispettivo < 0) {
        $errori[] = 'Corrispettivo non valido (lire/mq).';
    }
    $dati['corrispettivo'] = $corrispettivo ?? 0.0;

    $durata = peepIntero($post['durata'] ?? '');
    if ($durata === null || $durata < 0 || $durata > 99) {
        $errori[] = 'Durata della convenzione non valida (0-99 anni).';
    }
    $dati['durata'] = $durata ?? 0;

    $riscatto = peepIntero($post['riscatto'] ?? '0');
    if ($riscatto !== 0 && $riscatto !== 1) {
        $errori[] = 'Regime non valido.';
    }
    $dati['riscatto'] = $riscatto === 1 ? 1 : 0;

    return ['dati' => $dati, 'errori' => $errori];
}

/**
 * @param array<string, mixed> $post
 * @return array{dati: array<string, mixed>, errori: list<string>}
 */
function peepValidaEdificio(array $post): array
{
    $errori = [];
    $dati = [];

    foreach (['id_comparto' => 'Comparto', 'foglio' => 'Foglio', 'particella' => 'Particella',
              'superficie_area' => 'Superficie dell\'area'] as $campo => $etichetta) {
        $numero = peepIntero($post[$campo] ?? '');
        if ($numero === null || $numero <= 0) {
            $errori[] = "$etichetta non valido (intero maggiore di zero).";
        }
        $dati[$campo] = $numero ?? 0;
    }

    foreach (['denominazione' => 50, 'protocollo' => 50, 'titoli_edilizi' => 65535] as $campo => $max) {
        $testo = peepTesto($post[$campo] ?? '');
        if ($testo === null || mb_strlen($testo) > $max) {
            $errori[] = "Campo $campo non valido (massimo $max caratteri).";
            $testo = '';
        }
        $dati[$campo] = $testo;
    }

    $data = peepDataForm($post['data_agibilita'] ?? '');
    if ($data === false) {
        $errori[] = 'Data di agibilità non valida (aaaa-mm-gg).';
    }
    $dati['data_agibilita'] = $data === false ? null : $data;

    $dati['flag_k_riscatto_forzato'] = peepIntero($post['flag_k_riscatto_forzato'] ?? '0') === 1 ? 1 : 0;

    return ['dati' => $dati, 'errori' => $errori];
}
