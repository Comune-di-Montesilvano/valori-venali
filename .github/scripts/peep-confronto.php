<?php
/**
 * Confronto tra l'API PEEP legacy e api_peep.php su tutti gli edifici.
 *
 * Uso: php .github/scripts/peep-confronto.php <url_legacy> <url_nuovo>
 *   es. https://servizi.comune.montesilvano.pe.it/api/peep.php
 *       http://localhost:8080/api_peep.php
 *
 * Le differenze dovute alle correzioni decise (spec 2026-12-09-modulo-peep-design.md,
 * "Correzioni rispetto al legacy") sono "attese"; ogni altra differenza fa
 * uscire con codice 1. Stampa anche il riepilogo degli importi per edificio
 * (solo id e dati catastali, nessun nome).
 */

if ($argc !== 3) {
    fwrite(STDERR, "Uso: php peep-confronto.php <url_legacy> <url_nuovo>\n");
    exit(2);
}
[, $urlLegacy, $urlNuovo] = $argv;

/** Chiavi che possono differire per le correzioni 1-4 */
const ATTESE = [
    'riscatto_su_1000_millesimi.oneri_concessione_rivalutato',
    'riscatto_su_1000_millesimi.oneri_concessione_quota',
    'riscatto_su_1000_millesimi.riscatto_netto',
    'affrancazione_su_1000_millesimi.costo_riscatto',
    'affrancazione_su_1000_millesimi.riscatto_abbattuto',
    'affrancazione_su_1000_millesimi.differenza_in_anni',
    'affrancazione_su_1000_millesimi.coefficiente_riduzione',
    'affrancazione_su_1000_millesimi.coefficiente_superficie',
    'affrancazione_su_1000_millesimi.corrispettivo',
    'k_riscatto',
    'k_affrancazione',
    'quota_oneri_base',
    'differenza_anni',
    'riduzione_anni_residui',
];
/** Dipendono dall'istante della chiamata */
const IGNORATE = ['affrancazione_su_1000_millesimi.data_calcolo'];
const TOLLERANZA = 0.005;

function scarica(string $url): mixed
{
    $ctx = stream_context_create(['http' => ['timeout' => 20, 'ignore_errors' => true]]);
    $corpo = file_get_contents($url, false, $ctx);
    if ($corpo === false) {
        fwrite(STDERR, "Errore di rete: $url\n");
        exit(2);
    }

    return json_decode($corpo, true);
}

/**
 * @param array<string, string> $differenze percorso → descrizione
 */
function confronta(mixed $a, mixed $b, string $percorso, array &$differenze): void
{
    if (in_array($percorso, IGNORATE, true)) {
        return;
    }
    if (is_array($a) && is_array($b)) {
        foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $k) {
            $p = $percorso === '' ? (string) $k : "$percorso.$k";
            if (!array_key_exists($k, $a) || !array_key_exists($k, $b)) {
                if (!in_array($p, IGNORATE, true)) {
                    $differenze[$p] = array_key_exists($k, $a) ? 'assente nel nuovo' : 'solo nel nuovo';
                }
                continue;
            }
            confronta($a[$k], $b[$k], $p, $differenze);
        }
        return;
    }
    if (is_numeric($a) && is_numeric($b)) {
        $tolleranza = str_ends_with($percorso, 'giorni_differenza') ? 1.0 : TOLLERANZA;
        if (abs((float) $a - (float) $b) > $tolleranza) {
            $differenze[$percorso] = sprintf('%s → %s', $a, $b);
        }
        return;
    }
    if ((string) json_encode($a) !== (string) json_encode($b)) {
        $differenze[$percorso] = 'valore diverso';
    }
}

$sep = static fn (string $url): string => str_contains($url, '?') ? '&' : '?';
$opzioni = static fn (mixed $lista): array => is_array($lista) ? array_map(static fn ($o) => (string) $o['value'], $lista) : [];

$inattese = 0;
$riepilogo = [];

$fogliLegacy = $opzioni(scarica($urlLegacy . $sep($urlLegacy) . 'action=fogli'));
$fogliNuovo = $opzioni(scarica($urlNuovo . $sep($urlNuovo) . 'action=fogli'));
if ($fogliLegacy !== $fogliNuovo) {
    echo "NON ATTESA: elenco fogli diverso\n";
    $inattese++;
}

foreach ($fogliLegacy as $foglio) {
    $q = 'action=particelle&foglio=' . rawurlencode($foglio);
    $partLegacy = $opzioni(scarica($urlLegacy . $sep($urlLegacy) . $q));
    $partNuovo = $opzioni(scarica($urlNuovo . $sep($urlNuovo) . $q));
    if ($partLegacy !== $partNuovo) {
        echo "NON ATTESA: particelle del foglio $foglio diverse\n";
        $inattese++;
    }

    foreach ($partLegacy as $particella) {
        $q = 'action=calcolo&foglio=' . rawurlencode($foglio) . '&particella=' . rawurlencode($particella);
        $legacy = scarica($urlLegacy . $sep($urlLegacy) . $q);
        $nuovo = scarica($urlNuovo . $sep($urlNuovo) . $q);
        $l = is_array($legacy) ? ($legacy[0] ?? null) : null;
        $n = is_array($nuovo) ? ($nuovo[0] ?? null) : null;
        if (!is_array($l) || !is_array($n)) {
            echo "NON ATTESA: $foglio/$particella risposta non valida\n";
            $inattese++;
            continue;
        }

        $differenze = [];
        confronta($l, $n, '', $differenze);
        foreach ($differenze as $percorso => $descrizione) {
            $attesa = in_array($percorso, ATTESE, true);
            if ($percorso === 'riscatto_su_1000_millesimi.oneri_concessione_quota') {
                // Correzione 3: al massimo mezzo centesimo per mq
                $delta = abs((float) $l['riscatto_su_1000_millesimi']['oneri_concessione_quota']
                    - (float) $n['riscatto_su_1000_millesimi']['oneri_concessione_quota']);
                $attesa = $delta <= 0.005 * (float) $n['superficie_area'] + 0.01;
            }
            if (!$attesa) {
                echo "NON ATTESA: $foglio/$particella $percorso: $descrizione\n";
                $inattese++;
            }
        }

        $riepilogo[] = [
            'id'      => $n['edificio']['id_edificio'] ?? '?',
            'fp'      => "$foglio/$particella",
            'r_old'   => (float) $l['k_riscatto'] * 1000,
            'a_old'   => (float) $l['k_affrancazione'] * 1000,
            'r_new'   => (float) $n['k_riscatto'] * 1000,
            'a_new'   => (float) $n['k_affrancazione'] * 1000,
        ];
    }
}

echo "\nImporti su 1000 millesimi (€), diritti esclusi\n";
echo str_pad('id', 4) . str_pad('fg/part', 10) . str_pad('riscatto old', 15, ' ', STR_PAD_LEFT)
    . str_pad('riscatto new', 15, ' ', STR_PAD_LEFT) . str_pad('affranc. old', 15, ' ', STR_PAD_LEFT)
    . str_pad('affranc. new', 15, ' ', STR_PAD_LEFT) . str_pad('totale old', 15, ' ', STR_PAD_LEFT)
    . str_pad('totale new', 15, ' ', STR_PAD_LEFT) . "\n";
$euro = static fn (float $v): string => str_pad(number_format($v, 2, ',', '.'), 15, ' ', STR_PAD_LEFT);
foreach ($riepilogo as $r) {
    echo str_pad((string) $r['id'], 4) . str_pad($r['fp'], 10)
        . $euro($r['r_old']) . $euro($r['r_new']) . $euro($r['a_old']) . $euro($r['a_new'])
        . $euro($r['r_old'] + $r['a_old']) . $euro($r['r_new'] + $r['a_new']) . "\n";
}

echo "\n" . count($riepilogo) . " edifici confrontati, $inattese differenze non attese\n";
exit($inattese === 0 ? 0 : 1);
