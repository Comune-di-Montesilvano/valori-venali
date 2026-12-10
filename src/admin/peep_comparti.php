<?php
/**
 * Admin PEEP — Comparti (convenzioni)
 */
require_once __DIR__ . '/peep_init.php';

$pagina = APP_URL . '/admin/peep_comparti.php';
$messaggio = null;
$tipoMsg = 'success';
$form = null;      // valori da rimostrare nel form dopo un errore
$errori = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    if (isset($_POST['elimina'])) {
        $id = peepInteroPositivo($_POST['elimina']);
        if ($id === null || peepComparto($id) === null) {
            $messaggio = 'Comparto non trovato: forse è già stato eliminato.';
            $tipoMsg = 'danger';
        } elseif (peepEliminaComparto($id)) {
            $messaggio = 'Comparto eliminato.';
            $tipoMsg = 'warning';
        } else {
            $messaggio = 'Il comparto ha edifici collegati: eliminali o spostali prima di eliminare il comparto.';
            $tipoMsg = 'danger';
        }
    } else {
        $id = peepIntero($_POST['id_comparto'] ?? '');
        $esito = peepValidaComparto($_POST, peepIdDestinazioni());
        if ($id !== null && $id > 0 && peepComparto($id) === null) {
            $esito['errori'][] = "Il comparto non esiste più (eliminato da un'altra pagina?): salvalo come nuovo.";
            $id = null;
        }
        if ($esito['errori'] === []) {
            $id = peepSalvaComparto($id !== null && $id > 0 ? $id : null, $esito['dati']);
            header('Location: ' . $pagina . '?salvato=' . $id);
            exit;
        }
        $errori = $esito['errori'];
        $form = ['id_comparto' => $id] + $_POST;
    }
}

if (isset($_GET['salvato'])) {
    $messaggio = 'Comparto salvato.';
}

// Comparto in modifica (?id=) o nuovo (?nuovo)
if ($form === null && isset($_GET['id'])) {
    $id = peepIntero($_GET['id']);
    $form = $id === null ? null : peepComparto($id);
    if ($form === null) {
        $messaggio = 'Comparto non trovato.';
        $tipoMsg = 'danger';
    }
} elseif ($form === null && isset($_GET['nuovo'])) {
    $form = ['id_comparto' => null, 'durata' => '99', 'riscatto' => '1'];
}

$comparti = peepComparti();
$destinazioni = peepDestinazioni();

$isAdmin = true;
$pageTitle = 'PEEP – Comparti';
include __DIR__ . '/../layout/header.php';

$v = static fn (string $campo): string => htmlspecialchars(is_scalar($form[$campo] ?? null) ? (string) $form[$campo] : '');
?>

<nav aria-label="breadcrumb" class="mb-3">
  <ol class="breadcrumb">
    <li class="breadcrumb-item"><a href="<?= APP_URL ?>/admin/dashboard.php">Dashboard</a></li>
    <li class="breadcrumb-item active">PEEP – Comparti</li>
  </ol>
</nav>

<h2 class="h4 fw-bold mb-3">🏘 Aree PEEP</h2>
<?php peepSchede('peep_comparti.php'); ?>
<?php peepAvviso($messaggio, $tipoMsg); ?>

<?php if ($form !== null): ?>
  <div class="card mb-4">
    <div class="card-header"><?= ($form['id_comparto'] ?? null) ? '✏️ Modifica comparto #' . (int) $form['id_comparto'] : '➕ Nuovo comparto' ?></div>
    <div class="card-body p-4">
      <?php if ($errori): ?>
        <div class="alert alert-danger"><ul class="mb-0">
          <?php foreach ($errori as $e): ?><li><?= htmlspecialchars($e) ?></li><?php endforeach; ?>
        </ul></div>
      <?php endif; ?>
      <form method="post" action="<?= $pagina ?>">
        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
        <input type="hidden" name="id_comparto" value="<?= $v('id_comparto') ?>">
        <div class="row g-3">
          <div class="col-md-6">
            <label class="form-label fw-semibold" for="descrizione">Descrizione *</label>
            <input class="form-control" id="descrizione" name="descrizione" maxlength="250" required value="<?= $v('descrizione') ?>" placeholder="Es. PEEP n. 19">
          </div>
          <div class="col-md-6">
            <label class="form-label fw-semibold" for="ubicazione">Ubicazione</label>
            <input class="form-control" id="ubicazione" name="ubicazione" maxlength="250" value="<?= $v('ubicazione') ?>">
          </div>
          <div class="col-md-6">
            <label class="form-label fw-semibold" for="lotto">Lotto</label>
            <input class="form-control" id="lotto" name="lotto" maxlength="250" value="<?= $v('lotto') ?>">
          </div>
          <div class="col-md-6">
            <label class="form-label fw-semibold" for="costruttore">Costruttore</label>
            <input class="form-control" id="costruttore" name="costruttore" maxlength="250" value="<?= $v('costruttore') ?>">
          </div>
          <div class="col-md-4">
            <label class="form-label fw-semibold" for="data_convenzione">Data convenzione</label>
            <input class="form-control" type="date" id="data_convenzione" name="data_convenzione" value="<?= $v('data_convenzione') ?>">
            <div class="form-text">Decorrenza per ISTAT e anni trascorsi</div>
          </div>
          <div class="col-md-4">
            <label class="form-label fw-semibold" for="durata">Durata (anni)</label>
            <input class="form-control" type="number" min="0" max="99" id="durata" name="durata" value="<?= $v('durata') ?>">
          </div>
          <div class="col-md-4">
            <label class="form-label fw-semibold" for="riscatto">Regime</label>
            <select class="form-select" id="riscatto" name="riscatto">
              <option value="1" <?= (string) ($form['riscatto'] ?? '1') === '1' ? 'selected' : '' ?>>Diritto di superficie</option>
              <option value="0" <?= (string) ($form['riscatto'] ?? '1') === '0' ? 'selected' : '' ?>>Proprietà</option>
            </select>
          </div>
          <div class="col-md-12">
            <label class="form-label fw-semibold" for="id_destinazione">Zona PRG (destinazione urbanistica)</label>
            <select class="form-select" id="id_destinazione" name="id_destinazione">
              <option value="">— da indicare (provvisoriamente: destinazione PEEP di Impostazioni) —</option>
              <?php foreach ($destinazioni as $d): ?>
                <option value="<?= (int) $d['id_destinazione'] ?>" <?= (string) ($form['id_destinazione'] ?? '') === (string) $d['id_destinazione'] ? 'selected' : '' ?>>
                  <?= htmlspecialchars((string) $d['destinazione']) ?> (coeff. <?= htmlspecialchars(formattaImporto((float) $d['coefficiente_destinazione'], 4)) ?>)
                </option>
              <?php endforeach; ?>
            </select>
            <div class="form-text">Zona del terreno edificabile "puro", come nel calcolatore pubblico: il valore dell'area
              è quello del calcolatore per il foglio dell'edificio e questa zona, poi ridotto del 25% e preso al 60%.</div>
          </div>
          <div class="col-md-4">
            <label class="form-label fw-semibold" for="corrispettivo">Corrispettivo (lire/mq)</label>
            <input class="form-control" inputmode="decimal" id="corrispettivo" name="corrispettivo" value="<?= $v('corrispettivo') ?>">
            <div class="form-text">Oneri di concessione versati, in lire al mq</div>
          </div>
          <div class="col-md-4">
            <label class="form-label fw-semibold" for="superficie">Superficie comparto (mq)</label>
            <input class="form-control" type="number" min="0" id="superficie" name="superficie" value="<?= $v('superficie') ?>">
          </div>
          <div class="col-md-4">
            <label class="form-label fw-semibold" for="notaio">Notaio</label>
            <input class="form-control" id="notaio" name="notaio" maxlength="100" value="<?= $v('notaio') ?>">
          </div>
          <div class="col-md-4">
            <label class="form-label fw-semibold" for="repertorio">Repertorio</label>
            <input class="form-control" id="repertorio" name="repertorio" maxlength="100" value="<?= $v('repertorio') ?>">
          </div>
          <div class="col-md-4">
            <label class="form-label fw-semibold" for="raccolta">Raccolta</label>
            <input class="form-control" id="raccolta" name="raccolta" maxlength="100" value="<?= $v('raccolta') ?>">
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

<div class="card">
  <div class="card-header d-flex justify-content-between align-items-center">
    <span>Comparti <span class="badge bg-primary"><?= count($comparti) ?></span></span>
    <a class="btn btn-sm btn-primary" href="<?= $pagina ?>?nuovo=1">➕ Nuovo comparto</a>
  </div>
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
      <thead>
        <tr>
          <th class="ps-3">Descrizione</th><th>Ubicazione</th><th>Zona PRG</th><th>Convenzione</th><th class="text-end">Durata</th>
          <th class="text-end">Lire/mq</th><th>Regime</th><th class="text-end">Edifici</th><th style="width:190px"></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($comparti as $c): ?>
          <tr>
            <td class="ps-3 fw-semibold"><?= htmlspecialchars((string) $c['descrizione']) ?></td>
            <td><?= htmlspecialchars((string) $c['ubicazione']) ?></td>
            <td><?php if ($c['zona_prg'] !== null): ?><?= htmlspecialchars((string) $c['zona_prg']) ?><?php else: ?><span class="badge bg-warning text-dark">da indicare</span><?php endif; ?></td>
            <td><?= peepDataIt($c['data_convenzione']) ?></td>
            <td class="text-end"><?= (int) $c['durata'] ?></td>
            <td class="text-end"><?= formattaImporto((float) $c['corrispettivo']) ?></td>
            <td><?= (int) $c['riscatto'] === 1 ? 'Superficie' : 'Proprietà' ?></td>
            <td class="text-end">
              <a href="<?= APP_URL ?>/admin/peep_edifici.php?comparto=<?= (int) $c['id_comparto'] ?>"><?= (int) $c['n_edifici'] ?></a>
            </td>
            <td class="text-end pe-3">
              <a class="btn btn-sm btn-outline-primary" href="<?= $pagina ?>?id=<?= (int) $c['id_comparto'] ?>">Modifica</a>
              <form method="post" action="<?= $pagina ?>" class="d-inline" onsubmit="return confirm('Eliminare il comparto?')">
                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                <button type="submit" name="elimina" value="<?= (int) $c['id_comparto'] ?>" class="btn btn-sm btn-outline-danger">Elimina</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$comparti): ?>
          <tr><td colspan="9" class="text-center text-muted py-4">Nessun comparto.</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php include __DIR__ . '/../layout/footer.php'; ?>
