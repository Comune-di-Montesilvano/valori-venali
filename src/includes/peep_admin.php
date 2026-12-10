<?php
/**
 * Modulo PEEP, area admin: funzioni pure (soglie del cruscotto anomalie,
 * parsing del CSV dei coefficienti ISTAT, validazione dei form). Niente DB:
 * le scritture stanno in peep_db.php.
 */

require_once __DIR__ . '/calcolo.php';
require_once __DIR__ . '/peep.php';

/** Soglie del controllo di plausibilità del legacy (€ per 50 millesimi) */
const PEEP_SOGLIA_MIN = 1000.0;
const PEEP_SOGLIA_MAX = 6000.0;
const PEEP_MILLESIMI_CONTROLLO = 50;

/** Limiti delle colonne del DB: oltre, MariaDB rifiuta l'INSERT (pagina 500) */
const PEEP_INT_MAX = 2147483647;
const PEEP_LIRE_MAX = 999999999.99;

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

    if (preg_match('/^-?\d{1,18}$/', $testo) !== 1) {
        return null; // anche le cifre oltre int64: (int) le satura senza errore
    }

    return (int) $testo;
}

/** Campo numerico facoltativo: vuoto = 0 */
function peepVuotoZero(mixed $valore): mixed
{
    return is_string($valore) && trim($valore) === '' ? '0' : $valore;
}

/** Intero positivo da query string ("08" = 8), null se assente o non valido */
function peepInteroPositivo(mixed $valore): ?int
{
    $numero = is_string($valore) && ctype_digit($valore) ? peepIntero($valore) : null;

    return $numero !== null && $numero >= 1 && $numero <= PEEP_INT_MAX ? $numero : null;
}

/**
 * Lunghezza in caratteri di un testo UTF-8, null se non è UTF-8 valido.
 * Niente mb_strlen(): php:8.6-apache non include più mbstring.
 */
function peepLunghezza(string $testo): ?int
{
    $n = preg_match_all('/./su', $testo);

    return $n === false ? null : $n;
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
        $campi = array_map(static fn (string $c): string => trim(trim($c), '"'), explode(';', $linea));
        if ($i === 0 && preg_match('/^[\p{L} _]+$/u', $campi[0]) === 1) {
            continue; // intestazione (solo lettere: "anno"); "2O24" resta una riga di dati e dà errore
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
 * @param list<int>            $idDestinazioni zone PRG ammesse (omi_destinazione_urbanistica)
 * @return array{dati: array<string, mixed>, errori: list<string>}
 */
function peepValidaComparto(array $post, array $idDestinazioni = []): array
{
    $errori = [];
    $dati = [];

    foreach (['descrizione' => 250, 'lotto' => 250, 'ubicazione' => 250, 'costruttore' => 250,
              'notaio' => 100, 'repertorio' => 100, 'raccolta' => 100] as $campo => $max) {
        $testo = peepTesto($post[$campo] ?? '');
        $lunghezza = $testo === null ? null : peepLunghezza($testo);
        if ($testo === null || $lunghezza === null || $lunghezza > $max) {
            $errori[] = "Campo $campo non valido (massimo $max caratteri, testo UTF-8).";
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

    $superficie = peepIntero(peepVuotoZero($post['superficie'] ?? ''));
    if ($superficie === null || $superficie < 0 || $superficie > PEEP_INT_MAX) {
        $errori[] = 'Superficie del comparto non valida (mq interi).';
    }
    $dati['superficie'] = $superficie ?? 0;

    $corrispettivo = peepNumero(peepVuotoZero($post['corrispettivo'] ?? ''));
    if ($corrispettivo === null || $corrispettivo < 0 || $corrispettivo > PEEP_LIRE_MAX) {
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

    // Zona PRG: vuota = non ancora indicata (si usa la destinazione PEEP di Impostazioni)
    $dati['id_destinazione'] = null;
    $zona = $post['id_destinazione'] ?? '';
    if ($zona !== '') {
        $idZona = peepInteroPositivo($zona);
        if ($idZona === null || !in_array($idZona, $idDestinazioni, true)) {
            $errori[] = 'Zona PRG (destinazione urbanistica) non valida: sceglila dall\'elenco.';
        } else {
            $dati['id_destinazione'] = $idZona;
        }
    }

    return ['dati' => $dati, 'errori' => $errori];
}

/** Corrispettivo plausibile (lire/mq) per i comparti in diritto di superficie: fuori = probabile errore di battitura */
const PEEP_LIRE_MQ_MIN = 500.0;
const PEEP_LIRE_MQ_MAX = 30000.0;

/**
 * Dati dei comparti da verificare: corrispettivo fuori dall'intervallo
 * plausibile (entra nel calcolo degli oneri) e superficie del comparto minore
 * delle aree dei suoi edifici. Il controllo sul totale per 50 millesimi non li
 * vede quando il totale resta in soglia (es. 7,05 lire/mq invece di 7.050).
 *
 * @param iterable<array<string, mixed>> $comparti con superficie_edifici (somma delle aree, null se senza edifici)
 * @return list<string>
 */
function peepAnomalieComparti(iterable $comparti): array
{
    $elenco = [];
    foreach ($comparti as $c) {
        $corrispettivo = (float) $c['corrispettivo'];
        if ((int) $c['riscatto'] === 1 && ($corrispettivo < PEEP_LIRE_MQ_MIN || $corrispettivo > PEEP_LIRE_MQ_MAX)) {
            $elenco[] = $c['descrizione'] . ': corrispettivo ' . formattaImporto($corrispettivo)
                . " lire/mq fuori dall'intervallo plausibile ("
                . number_format(PEEP_LIRE_MQ_MIN, 0, ',', '.') . '-' . number_format(PEEP_LIRE_MQ_MAX, 0, ',', '.') . ')';
        }
        $edifici = $c['superficie_edifici'] ?? null;
        if ($edifici !== null && (int) $c['superficie'] < (int) $edifici) {
            $elenco[] = $c['descrizione'] . ': superficie del comparto (' . number_format((int) $c['superficie'], 0, ',', '.')
                . ' mq) minore delle aree dei suoi edifici (' . number_format((int) $edifici, 0, ',', '.') . ' mq)';
        }
    }

    return $elenco;
}

/**
 * Comparti senza zona PRG o con una zona che non esiste più nel calcolatore.
 *
 * @param iterable<array<string, mixed>> $comparti
 * @param list<int>                      $idDestinazioni
 * @return list<string>
 */
function peepCompartiSenzaZona(iterable $comparti, array $idDestinazioni): array
{
    $elenco = [];
    foreach ($comparti as $c) {
        $id = $c['id_destinazione'] ?? null;
        if ($id === null || $id === '') {
            $elenco[] = $c['descrizione'] . ' (zona PRG da indicare)';
        } elseif (!in_array((int) $id, $idDestinazioni, true)) {
            $elenco[] = $c['descrizione'] . ' (zona PRG inesistente)';
        }
    }

    return $elenco;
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
        if ($numero === null || $numero <= 0 || $numero > PEEP_INT_MAX) {
            $errori[] = "$etichetta non valido (numero intero da 1 a " . PEEP_INT_MAX . ').';
        }
        $dati[$campo] = $numero ?? 0;
    }

    foreach (['denominazione' => 50, 'protocollo' => 50, 'titoli_edilizi' => 65535] as $campo => $max) {
        $testo = peepTesto($post[$campo] ?? '');
        $lunghezza = $testo === null ? null : peepLunghezza($testo);
        if ($testo === null || $lunghezza === null || $lunghezza > $max) {
            $errori[] = "Campo $campo non valido (massimo $max caratteri, testo UTF-8).";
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

/**
 * Parametri PEEP da salvare in `settings`. Gli id devono esistere tra quelli
 * offerti (0 = nessun abbattimento).
 *
 * @param array<string, mixed> $post
 * @param list<int>            $idDestinazioni
 * @param list<int>            $idAbbattimenti
 * @return array{dati: array<string, string>, errori: list<string>}
 */
function peepValidaParametri(array $post, array $idDestinazioni, array $idAbbattimenti): array
{
    $errori = [];

    $destinazione = peepIntero($post['destinazione'] ?? '');
    if ($destinazione === null || !in_array($destinazione, $idDestinazioni, true)) {
        $errori[] = 'Destinazione urbanistica non valida.';
    }
    $abbattimento = peepIntero($post['abbattimento'] ?? '');
    if ($abbattimento === null || ($abbattimento !== 0 && !in_array($abbattimento, $idAbbattimenti, true))) {
        $errori[] = 'Coefficiente di abbattimento non valido.';
    }
    $diritti = peepNumero($post['diritti'] ?? '');
    if ($diritti === null || $diritti < 0 || abs($diritti - arrotondaImporto($diritti)) > 1e-9) {
        $errori[] = 'Diritti di istruttoria non validi (euro, maggiore o uguale a zero, al massimo 2 decimali).';
    }

    return [
        'dati' => $errori !== [] ? [] : [
            'PEEP_ID_DESTINAZIONE' => (string) $destinazione,
            'PEEP_ID_ABBATTIMENTO' => (string) $abbattimento,
            'PEEP_IMPORTO_DIRITTI' => (string) $diritti,
        ],
        'errori' => $errori,
    ];
}

/**
 * Causa probabile di un'anomalia, dal calcolo dell'edificio (risposta
 * `calcolo` dell'API, per 1000 millesimi). null = comparto inesistente.
 *
 * @param array<string, mixed>|null $calcolo
 */
function peepCausaAnomalia(string $tipo, ?array $calcolo): string
{
    if ($calcolo === null) {
        return 'Il comparto dell\'edificio non esiste: scegliere un comparto valido.';
    }
    $valoreMq = (float) ($calcolo['valore_area_mq'] ?? 0);
    if ($valoreMq <= 0) {
        return 'Valore OMI dell\'area assente: controllare l\'abbinamento foglio → zona OMI e i valori della zona.';
    }
    $riscatto = is_array($calcolo['riscatto_su_1000_millesimi'] ?? null) ? $calcolo['riscatto_su_1000_millesimi'] : [];
    $superficie = (int) ($calcolo['superficie_area'] ?? 0);
    $lire = (float) ($riscatto['oneri_concessione_mq_lire'] ?? 0);

    if ($tipo === 'nullo') {
        $quotaNetta = (float) ($riscatto['quota_riscatto_lorda'] ?? 0) * PEEP_PERCENTUALE_VALORE_VENALE * PEEP_ABBATTIMENTO_VALORE;
        $oneri = (float) ($riscatto['oneri_concessione_quota'] ?? 0);
        if ($oneri >= $quotaNetta) {
            return sprintf(
                'Gli oneri rivalutati (%s €) superano il valore riconosciuto dell\'area (%s €): verificare il corrispettivo del comparto (%s lire/mq).',
                formattaImporto($oneri),
                formattaImporto($quotaNetta),
                formattaImporto($lire, 0)
            );
        }

        return 'Verificare la data e la durata della convenzione del comparto.';
    }

    return $tipo === 'sotto_soglia'
        ? sprintf('Totale basso: verificare la superficie dell\'area (%d mq) e il corrispettivo (%s lire/mq).', $superficie, formattaImporto($lire, 0))
        : sprintf('Totale alto: verificare la superficie dell\'area (%d mq), il valore OMI (%s €/mq) e la data della convenzione.', $superficie, formattaImporto($valoreMq));
}

/**
 * Comparti il cui mese di convenzione non ha un coefficiente nelle righe
 * indicate: per loro gli oneri non verrebbero rivalutati (coefficiente 1).
 *
 * @param list<array{anno: int, mese: int, indice: float}> $righe
 * @param iterable<array<string, mixed>>                   $comparti con descrizione e data_convenzione
 * @return list<string> "descrizione (mm/aaaa)"
 */
function peepMesiConvenzioneMancanti(array $righe, iterable $comparti): array
{
    $presenti = [];
    foreach ($righe as $r) {
        $presenti[sprintf('%04d-%02d', $r['anno'], $r['mese'])] = true;
    }
    $mancanti = [];
    foreach ($comparti as $c) {
        $data = peepDataConvenzione($c['data_convenzione'] ?? null);
        if ($data !== null && !isset($presenti[$data->format('Y-m')])) {
            $mancanti[] = sprintf('%s (%s)', (string) ($c['descrizione'] ?? ''), $data->format('m/Y'));
        }
    }

    return $mancanti;
}

/** Variazione massima accettata tra due indici FOI: oltre, i valori sono quasi certamente sbagliati */
const PEEP_FOI_FATTORE_MIN = 0.8;
const PEEP_FOI_FATTORE_MAX = 1.25;

/**
 * Aggiunta di un mese dal form: indice FOI del nuovo mese e del mese di
 * riferimento attuale (quello con coefficiente 1), da cui il fattore che
 * riporta tutti i coefficienti al nuovo mese.
 *
 * @param array<string, mixed> $post
 * @param array{anno: int, mese: int}|null $riferimento
 * @return array{errori: list<string>, dati: array{anno: int, mese: int, foi_nuovo: float, foi_attuale: float, fattore: float}|null}
 */
function peepValidaNuovoMeseIstat(array $post, ?array $riferimento): array
{
    $errori = [];
    if ($riferimento === null) {
        return ['errori' => ['Non c\'è un mese di riferimento (coefficiente 1): importa prima la tabella completa dei coefficienti.'], 'dati' => null];
    }

    $anno = peepIntero($post['anno'] ?? '');
    $mese = peepIntero($post['mese'] ?? '');
    if ($mese === null || $mese < 1 || $mese > 12) {
        $errori[] = 'Mese non valido (da 1 a 12).';
    }
    if ($anno === null || $anno < PEEP_ANNO_MIN || $anno > PEEP_ANNO_MAX) {
        $errori[] = 'Anno non valido (da ' . PEEP_ANNO_MIN . ' a ' . PEEP_ANNO_MAX . ').';
    }
    if ($anno !== null && $mese !== null && $errori === []
        && $anno * 12 + $mese <= $riferimento['anno'] * 12 + $riferimento['mese']) {
        $errori[] = sprintf('Il nuovo mese deve essere successivo a quello di riferimento attuale (%02d/%04d).', $riferimento['mese'], $riferimento['anno']);
    }

    $foiNuovo = peepNumero($post['foi_nuovo'] ?? '');
    $foiAttuale = peepNumero($post['foi_attuale'] ?? '');
    if ($foiNuovo === null || $foiNuovo <= 0) {
        $errori[] = 'Indice FOI del nuovo mese non valido (numero maggiore di zero).';
    }
    if ($foiAttuale === null || $foiAttuale <= 0) {
        $errori[] = sprintf('Indice FOI di %02d/%04d non valido (numero maggiore di zero).', $riferimento['mese'], $riferimento['anno']);
    }
    if ($errori !== [] || $anno === null) {
        return ['errori' => $errori, 'dati' => null];
    }

    $fattore = $foiNuovo / $foiAttuale;
    if ($fattore < PEEP_FOI_FATTORE_MIN || $fattore > PEEP_FOI_FATTORE_MAX) {
        return ['errori' => [sprintf('Variazione del %s%% tra i due indici: controlla i valori inseriti.', formattaImporto(($fattore - 1) * 100, 1))], 'dati' => null];
    }

    return ['errori' => [], 'dati' => [
        'anno' => $anno, 'mese' => $mese, 'foi_nuovo' => $foiNuovo, 'foi_attuale' => $foiAttuale, 'fattore' => $fattore,
    ]];
}

/**
 * Coefficienti riportati al nuovo mese di riferimento: ognuno moltiplicato per
 * il fattore (FOI nuovo / FOI attuale) e arrotondato a 6 decimali come nella
 * colonna; il nuovo mese entra con coefficiente 1.
 *
 * @param list<array{anno: int, mese: int, indice: float}> $righe
 * @return list<array{anno: int, mese: int, indice: float}>
 */
function peepRicalcolaIstat(array $righe, int $anno, int $mese, float $fattore): array
{
    $nuove = [];
    foreach ($righe as $r) {
        $nuove[] = ['anno' => $r['anno'], 'mese' => $r['mese'], 'indice' => arrotondaImporto($r['indice'] * $fattore, 6)];
    }
    $nuove[] = ['anno' => $anno, 'mese' => $mese, 'indice' => 1.0];

    return $nuove;
}
