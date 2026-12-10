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

/**
 * Pannello dei controlli (come il cruscotto del vecchio /peep): mese ISTAT,
 * comparti senza coefficiente, edifici anomali con la causa, duplicati.
 *
 * @param array{anomalie: list<array{edificio: array<string, mixed>, calcolo: array<string, mixed>|null, valore: float, tipo: string}>, duplicati: list<array<string, mixed>>, istat: array{anno: int, mese: int}|null, senza_istat: list<string>, senza_zona: list<string>, comparti: list<string>} $c
 */
function peepPannelloControlli(array $c): void
{
?>
<div class="card mb-4">
  <div class="card-header d-flex justify-content-between align-items-center">
    <span>🔎 Controlli</span>
    <span class="badge <?= peepNumeroSegnalazioni($c) > 0 ? 'bg-warning text-dark' : 'bg-success' ?>"><?= peepNumeroSegnalazioni($c) ?> segnalazioni</span>
  </div>
  <div class="card-body">
    <?php if ($c['istat'] === null): ?>
      <div class="alert alert-danger">Coefficienti ISTAT assenti o senza mese di riferimento (coefficiente 1).
        <a href="<?= APP_URL ?>/admin/peep_istat.php">Importa</a></div>
    <?php else: ?>
      <p class="mb-3">Coefficienti ISTAT aggiornati a <strong><?= sprintf('%02d/%04d', $c['istat']['mese'], $c['istat']['anno']) ?></strong>.</p>
    <?php endif; ?>

    <?php if ($c['senza_zona']): ?>
      <div class="alert alert-warning">Comparti senza zona PRG: il valore dell'area usa provvisoriamente la destinazione
        PEEP di Impostazioni invece del terreno edificabile della zona. Indicala nella scheda del comparto:
        <?= htmlspecialchars(implode(', ', $c['senza_zona'])) ?>.
        <a href="<?= APP_URL ?>/admin/peep_comparti.php">Comparti</a></div>
    <?php endif; ?>

    <?php if ($c['comparti']): ?>
      <div class="alert alert-warning">Dati dei comparti da verificare sulla convenzione:
        <ul class="mb-0">
          <?php foreach ($c['comparti'] as $riga): ?><li><?= htmlspecialchars($riga) ?></li><?php endforeach; ?>
        </ul>
        <a href="<?= APP_URL ?>/admin/peep_comparti.php">Comparti</a></div>
    <?php endif; ?>

    <?php if ($c['senza_istat']): ?>
      <div class="alert alert-warning">Comparti senza coefficiente ISTAT per il mese della convenzione (oneri non rivalutati):
        <?= htmlspecialchars(implode(', ', $c['senza_istat'])) ?>.</div>
    <?php endif; ?>

    <?php if (!$c['anomalie'] && !$c['duplicati']): ?>
      <div class="alert alert-success mb-0">Nessun edificio con corrispettivo anomalo e nessun duplicato catastale.</div>
    <?php endif; ?>

    <?php if ($c['anomalie']): ?>
      <h3 class="h6 fw-bold">Edifici con corrispettivo anomalo (<?= count($c['anomalie']) ?>)</h3>
      <p class="small text-muted">Riscatto + affrancazione per <?= PEEP_MILLESIMI_CONTROLLO ?> millesimi nullo, sotto
        <?= formattaImporto(PEEP_SOGLIA_MIN) ?> € o sopra <?= formattaImporto(PEEP_SOGLIA_MAX) ?> €. Gli edifici verificati
        si escludono spuntando "valore verificato (forzato)".</p>
      <div class="table-responsive mb-3">
        <table class="table table-sm align-middle">
          <thead><tr><th>Edificio</th><th>Comparto</th><th class="text-end">Fg/Part.</th><th class="text-end">Totale <?= PEEP_MILLESIMI_CONTROLLO ?> ‰</th><th>Causa probabile</th><th></th></tr></thead>
          <tbody>
            <?php foreach ($c['anomalie'] as $a): $e = $a['edificio']; ?>
              <tr class="<?= $a['tipo'] === 'nullo' ? 'table-danger' : 'table-warning' ?>">
                <td><?= htmlspecialchars((string) $e['denominazione']) ?> <span class="text-muted small">#<?= (int) $e['id_edificio'] ?></span></td>
                <td><?= htmlspecialchars((string) $e['comparto']) ?></td>
                <td class="text-end"><?= (int) $e['foglio'] ?>/<?= (int) $e['particella'] ?></td>
                <td class="text-end"><?= formattaImporto($a['valore']) ?> €</td>
                <td class="small"><?= htmlspecialchars(peepCausaAnomalia($a['tipo'], $a['calcolo'])) ?></td>
                <td class="text-nowrap">
                  <a class="btn btn-sm btn-outline-primary" href="<?= APP_URL ?>/admin/peep_edifici.php?id=<?= (int) $e['id_edificio'] ?>">Edificio</a>
                  <a class="btn btn-sm btn-outline-secondary" href="<?= APP_URL ?>/admin/peep_comparti.php?id=<?= (int) $e['id_comparto'] ?>">Comparto</a>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>

    <?php if ($c['duplicati']): ?>
      <h3 class="h6 fw-bold">Duplicati catastali (<?= count($c['duplicati']) ?>)</h3>
      <p class="small text-muted">Stesso foglio e particella su più edifici: il simulatore usa il primo inserito.</p>
      <ul class="mb-0">
        <?php foreach ($c['duplicati'] as $d): ?>
          <li>Foglio <?= (int) $d['foglio'] ?>, particella <?= (int) $d['particella'] ?>:
            <?php foreach (explode(',', (string) $d['edifici']) as $id): ?>
              <a href="<?= APP_URL ?>/admin/peep_edifici.php?id=<?= (int) $id ?>">#<?= (int) $id ?></a>
            <?php endforeach; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </div>
</div>
<?php
}
