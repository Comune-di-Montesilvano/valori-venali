<?php
/**
 * API JSON del modulo PEEP per il simulatore form.io del sito istituzionale
 * (riscatto del diritto di superficie e affrancazione dei vincoli).
 * Stesso contratto di servizi…/api/peep.php, che sostituisce:
 *
 *   ?action=fogli                         → [{label, value}]
 *   ?action=particelle&foglio=F           → [{label, value}]
 *   ?action=calcolo&foglio=F&particella=P → [ {…} ]  (anche &id_edificio=N)
 *
 * Attiva solo con PEEP_ENABLED=true.
 */

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/peep_db.php';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET');
header('Content-Type: application/json; charset=utf-8');

/** @param mixed $dati */
function peepRispondi(int $codice, $dati): never
{
    http_response_code($codice);
    echo json_encode($dati, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Intero positivo da query string, null se assente o non valido */
function peepParametroIntero(string $nome): ?int
{
    $valore = filter_input(INPUT_GET, $nome, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    return is_int($valore) ? $valore : null;
}

/**
 * @param list<string> $valori
 * @return list<array{label: string, value: string}>
 */
function peepOpzioni(array $valori): array
{
    return array_map(static fn (string $v): array => ['label' => $v, 'value' => $v], $valori);
}

if (!PEEP_ENABLED) {
    peepRispondi(404, ['error' => 'Modulo PEEP non attivo']);
}

peepSchema();

$azione = is_string($_GET['action'] ?? null) ? $_GET['action'] : '';

switch ($azione) {
    case 'fogli':
        peepRispondi(200, peepOpzioni(peepFogli()));

    case 'particelle':
        $foglio = peepParametroIntero('foglio');
        peepRispondi(200, $foglio === null ? [] : peepOpzioni(peepParticelle($foglio)));

    case 'calcolo':
        $idEdificio = peepParametroIntero('id_edificio');
        $foglio = peepParametroIntero('foglio');
        $particella = peepParametroIntero('particella');

        $edificio = match (true) {
            $idEdificio !== null                     => peepEdificio($idEdificio),
            $foglio !== null && $particella !== null => peepEdificioCatastale($foglio, $particella),
            default                                  => null,
        };
        $comparto = $edificio === null ? null : peepComparto((int) $edificio['id_comparto']);
        if ($edificio === null || $comparto === null) {
            peepRispondi(404, ['error' => 'Edificio non trovato']);
        }

        $dataConvenzione = peepDataConvenzione($comparto['data_convenzione']);
        $indiceIstat = $dataConvenzione === null
            ? null
            : peepIndiceIstat((int) $dataConvenzione->format('Y'), (int) $dataConvenzione->format('n'));

        // Array di un elemento: lo richiedono i select nascosti di form.io
        peepRispondi(200, [peepRispostaCalcolo(
            $edificio,
            $comparto,
            peepDatiOmi((int) $edificio['foglio']),
            $indiceIstat,
            peepImportoDiritti(),
            new DateTimeImmutable('now', new DateTimeZone('Europe/Rome'))
        )]);

    default:
        peepRispondi(400, ['error' => 'Azione non valida. Utilizzare action=fogli, action=particelle o action=calcolo']);
}
