<?php
/**
 * Avvio comune delle pagine admin PEEP: autenticazione, modulo attivo, schema.
 * Con PEEP_ENABLED=false le pagine rispondono 404.
 */
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/peep_db.php';

requireAuth();

if (!PEEP_ENABLED) {
    http_response_code(404);
    exit('Modulo PEEP non attivo');
}

peepSchema();

/** Schede di navigazione del modulo */
function peepSchede(string $attiva): void
{
    $schede = [
        'peep_edifici.php'  => '🏢 Edifici',
        'peep_comparti.php' => '📁 Comparti',
        'peep_istat.php'    => '📈 Coefficienti ISTAT',
    ];
    echo '<ul class="nav nav-tabs mb-4">';
    foreach ($schede as $pagina => $etichetta) {
        $classe = $pagina === $attiva ? 'nav-link active' : 'nav-link';
        echo '<li class="nav-item"><a class="' . $classe . '" href="' . htmlspecialchars(APP_URL . '/admin/' . $pagina) . '">'
            . htmlspecialchars($etichetta) . '</a></li>';
    }
    echo '</ul>';
}

/** Messaggio di esito (successo/errore) */
function peepAvviso(?string $messaggio, string $tipo): void
{
    if ($messaggio === null || $messaggio === '') {
        return;
    }
    echo '<div class="alert alert-' . htmlspecialchars($tipo) . '" role="alert">' . nl2br(htmlspecialchars($messaggio)) . '</div>';
}

/** Data `Y-m-d` del DB in formato italiano, '—' se assente */
function peepDataIt(mixed $data): string
{
    $d = is_string($data) ? DateTimeImmutable::createFromFormat('!Y-m-d', $data) : false;

    return $d === false ? '—' : $d->format('d/m/Y');
}
