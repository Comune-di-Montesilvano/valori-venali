<?php
/**
 * Admin PEEP — Edifici
 */
require_once __DIR__ . '/peep_init.php';

$pagina = APP_URL . '/admin/peep_edifici.php';
$messaggio = null;
$tipoMsg = 'success';
$form = null;
$errori = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    if (isset($_POST['elimina'])) {
        $id = peepInteroPositivo($_POST['elimina']);
        if ($id === null || peepEdificio($id) === null) {
            $messaggio = 'Edificio non trovato: forse è già stato eliminato.';
            $tipoMsg = 'danger';
        } else {
            peepEliminaEdificio($id);
            $messaggio = 'Edificio eliminato.';
            $tipoMsg = 'warning';
        }
    } else {
        $id = peepIntero($_POST['id_edificio'] ?? '');
        $esito = peepValidaEdificio($_POST);
        if ($esito['errori'] === [] && peepComparto((int) $esito['dati']['id_comparto']) === null) {
            $esito['errori'][] = 'Il comparto scelto non esiste.';
        }
        if ($id !== null && $id > 0 && peepEdificio($id) === null) {
            $esito['errori'][] = "L'edificio non esiste più (eliminato da un'altra pagina?): salvalo come nuovo.";
            $id = null;
        }
        if ($esito['errori'] === []) {
            $id = peepSalvaEdificio($id !== null && $id > 0 ? $id : null, $esito['dati']);
            header('Location: ' . $pagina . '?salvato=' . $id);
            exit;
        }
        $errori = $esito['errori'];
        $form = ['id_edificio' => $id] + $_POST;
    }
}

if (isset($_GET['salvato'])) {
    $messaggio = 'Edificio salvato.';
}

if ($form === null && isset($_GET['id'])) {
    $id = peepIntero($_GET['id']);
    $form = $id === null ? null : peepEdificio($id);
    if ($form === null) {
        $messaggio = 'Edificio non trovato.';
        $tipoMsg = 'danger';
    }
} elseif ($form === null && isset($_GET['nuovo'])) {
    $form = ['id_edificio' => null, 'id_comparto' => peepIntero($_GET['comparto'] ?? '')];
}

$filtroComparto = peepIntero($_GET['comparto'] ?? '');
$comparti = peepComparti();
$edifici = peepEdifici($filtroComparto);
$oggi = new DateTimeImmutable('now', new DateTimeZone('Europe/Rome'));

$isAdmin = true;
$pageTitle = 'PEEP – Edifici';
include __DIR__ . '/../layout/header.php';

$v = static fn (string $campo): string => htmlspecialchars(is_scalar($form[$campo] ?? null) ? (string) $form[$campo] : '');
?>

<nav aria-label="breadcrumb" class="mb-3">
  <ol class="breadcrumb">
    <li class="breadcrumb-item"><a href="<?= APP_URL ?>/admin/dashboard.php">Dashboard</a></li>
    <li class="breadcrumb-item active">PEEP – Edifici</li>
  </ol>
</nav>

<h2 class="h4 fw-bold mb-3">🏘 Aree PEEP</h2>
<?php peepSchede('peep_edifici.php'); ?>
<?php peepAvviso($messaggio, $tipoMsg); ?>

<?php if ($form === null) { peepPannelloControlli(peepControlli($oggi)); } ?>

<?php if ($form !== null): ?>
  <div class="card mb-4">
    <div class="card-header"><?= ($form['id_edificio'] ?? null) ? '✏️ Modifica edificio #' . (int) $form['id_edificio'] : '➕ Nuovo edificio' ?></div>
    <div class="card-body p-4">
      <?php if ($errori): ?>
        <div class="alert alert-danger"><ul class="mb-0">
          <?php foreach ($errori as $e): ?><li><?= htmlspecialchars($e) ?></li><?php endforeach; ?>
        </ul></div>
      <?php endif; ?>
      <form method="post" action="<?= $pagina ?>">
        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
        <input type="hidden" name="id_edificio" value="<?= $v('id_edificio') ?>">
        <div class="row g-3">
          <div class="col-md-6">
            <label class="form-label fw-semibold" for="id_comparto">Comparto *</label>
            <select class="form-select" id="id_comparto" name="id_comparto" required>
              <option value="">— Seleziona —</option>
              <?php foreach ($comparti as $c): ?>
                <option value="<?= (int) $c['id_comparto'] ?>" <?= (string) ($form['id_comparto'] ?? '') === (string) $c['id_comparto'] ? 'selected' : '' ?>>
                  <?= htmlspecialchars($c['descrizione'] . ($c['ubicazione'] !== '' ? ' – ' . $c['ubicazione'] : '')) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-6">
            <label class="form-label fw-semibold" for="denominazione">Denominazione</label>
            <input class="form-control" id="denominazione" name="denominazione" maxlength="50" value="<?= $v('denominazione') ?>">
          </div>
          <div class="col-md-3">
            <label class="form-label fw-semibold" for="foglio">Foglio *</label>
            <input class="form-control" type="number" min="1" id="foglio" name="foglio" required value="<?= $v('foglio') ?>">
          </div>
          <div class="col-md-3">
            <label class="form-label fw-semibold" for="particella">Particella *</label>
            <input class="form-control" type="number" min="1" id="particella" name="particella" required value="<?= $v('particella') ?>">
          </div>
          <div class="col-md-3">
            <label class="form-label fw-semibold" for="superficie_area">Superficie area (mq) *</label>
            <input class="form-control" type="number" min="1" id="superficie_area" name="superficie_area" required value="<?= $v('superficie_area') ?>">
          </div>
          <div class="col-md-3">
            <label class="form-label fw-semibold" for="data_agibilita">Data agibilità</label>
            <input class="form-control" type="date" id="data_agibilita" name="data_agibilita" value="<?= $v('data_agibilita') ?>">
          </div>
          <div class="col-md-4">
            <label class="form-label fw-semibold" for="protocollo">Protocollo</label>
            <input class="form-control" id="protocollo" name="protocollo" maxlength="50" value="<?= $v('protocollo') ?>">
          </div>
          <div class="col-md-8">
            <label class="form-label fw-semibold" for="titoli_edilizi">Titoli edilizi</label>
            <textarea class="form-control" id="titoli_edilizi" name="titoli_edilizi" rows="2"><?= $v('titoli_edilizi') ?></textarea>
          </div>
          <div class="col-12">
            <div class="form-check">
              <input class="form-check-input" type="checkbox" value="1" id="flag_k_riscatto_forzato" name="flag_k_riscatto_forzato"
                     <?= (string) ($form['flag_k_riscatto_forzato'] ?? '0') === '1' ? 'checked' : '' ?>>
              <label class="form-check-label" for="flag_k_riscatto_forzato">
                Valore verificato (forzato): non segnalare in dashboard anche se fuori soglia
                (<?= formattaImporto(PEEP_SOGLIA_MIN) ?> – <?= formattaImporto(PEEP_SOGLIA_MAX) ?> € per <?= PEEP_MILLESIMI_CONTROLLO ?> millesimi)
              </label>
            </div>
          </div>
        </div>
        <div class="mt-4 d-flex gap-2">
          <button type="submit" name="salva" class="btn btn-primary">Salva</button>
          <a class="btn btn-outline-secondary" href="<?= $pagina ?>">Annulla</a>
        </div>
      </form>
    </div>
  </div>
<?php endif; ?>

<form method="get" action="<?= $pagina ?>" class="row g-2 align-items-end mb-3">
  <div class="col-md-6">
    <label class="form-label small" for="filtro">Comparto</label>
    <select class="form-select" id="filtro" name="comparto" onchange="this.form.submit()">
      <option value="">Tutti</option>
      <?php foreach ($comparti as $c): ?>
        <option value="<?= (int) $c['id_comparto'] ?>" <?= $filtroComparto === (int) $c['id_comparto'] ? 'selected' : '' ?>>
          <?= htmlspecialchars($c['descrizione'] . ($c['ubicazione'] !== '' ? ' – ' . $c['ubicazione'] : '')) ?>
        </option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="col-md-6 text-end">
    <a class="btn btn-primary" href="<?= $pagina ?>?nuovo=1<?= $filtroComparto ? '&comparto=' . $filtroComparto : '' ?>">➕ Nuovo edificio</a>
  </div>
</form>

<div class="card">
  <div class="card-header">Edifici <span class="badge bg-primary"><?= count($edifici) ?></span></div>
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
      <thead>
        <tr>
          <th class="ps-3">Denominazione</th><th>Comparto</th><th class="text-end">Fg/Part.</th><th class="text-end">Mq area</th>
          <th class="text-end">Totale 50 ‰</th><th>Controllo</th><th style="width:190px"></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($edifici as $e):
            $calcolo = peepCalcolaEdificio($e, $oggi);
            $valore = $calcolo === null ? 0.0 : peepValoreControllo((float) $calcolo['k_riscatto'], (float) $calcolo['k_affrancazione']);
            $anomalia = peepAnomalia($valore);
            $forzato = (int) $e['flag_k_riscatto_forzato'] === 1;
        ?>
          <tr class="<?= $anomalia !== null && !$forzato ? 'table-warning' : '' ?>">
            <td class="ps-3 fw-semibold"><?= htmlspecialchars((string) $e['denominazione']) ?> <span class="text-muted small">#<?= (int) $e['id_edificio'] ?></span></td>
            <td><?= htmlspecialchars((string) $e['comparto']) ?></td>
            <td class="text-end"><?= (int) $e['foglio'] ?>/<?= (int) $e['particella'] ?></td>
            <td class="text-end"><?= (int) $e['superficie_area'] ?></td>
            <td class="text-end"><?= formattaImporto($valore) ?> €</td>
            <td>
              <?php if ($anomalia === null): ?>
                <span class="badge bg-success">OK</span>
              <?php elseif ($forzato): ?>
                <span class="badge bg-secondary">Forzato</span>
              <?php else: ?>
                <span class="badge bg-warning text-dark"><?= htmlspecialchars(['nullo' => 'Valore 0', 'sotto_soglia' => 'Sotto soglia', 'sopra_soglia' => 'Sopra soglia'][$anomalia]) ?></span>
              <?php endif; ?>
            </td>
            <td class="text-end pe-3">
              <a class="btn btn-sm btn-outline-primary" href="<?= $pagina ?>?id=<?= (int) $e['id_edificio'] ?>">Modifica</a>
              <form method="post" action="<?= $pagina ?>" class="d-inline" onsubmit="return confirm('Eliminare l\'edificio? Il simulatore non lo troverà più.')">
                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                <button type="submit" name="elimina" value="<?= (int) $e['id_edificio'] ?>" class="btn btn-sm btn-outline-danger">Elimina</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$edifici): ?>
          <tr><td colspan="7" class="text-center text-muted py-4">Nessun edificio.</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php include __DIR__ . '/../layout/footer.php'; ?>
