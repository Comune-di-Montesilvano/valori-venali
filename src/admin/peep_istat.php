<?php
/**
 * Admin PEEP — Coefficienti di rivalutazione ISTAT
 *
 * Aggiornamento mensile dal form: indice FOI del nuovo mese e di quello di
 * riferimento → riepilogo → conferma, che riporta tutti i coefficienti al
 * nuovo mese. Il CSV (avanzato) sostituisce tutta la tabella: upload →
 * anteprima (in sessione, con token) → conferma.
 */
require_once __DIR__ . '/peep_init.php';
require_once __DIR__ . '/../includes/upload_chunk.php';

const PEEP_ISTAT_MAX_BYTES = 1048576;

$pagina = APP_URL . '/admin/peep_istat.php';
$messaggio = null;
$tipoMsg = 'success';
$errori = [];
$riproponi = false; // anteprima da rimostrare (manca la conferma dei mesi scoperti)
$nuovoMese = null;  // riepilogo del mese da aggiungere, in attesa di conferma
$erroriMese = [];
$inputMese = [];

// Scarico dei coefficienti attuali nello stesso formato dell'import
if (isset($_GET['esporta'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="peep_coefficienti_istat.csv"');
    echo "anno;mese;coefficiente\r\n";
    foreach (peepIndiciIstat(PHP_INT_MAX) as $r) {
        echo (int) $r['anno'] . ';' . (int) $r['mese'] . ';' . str_replace('.', ',', (string) $r['indice']) . "\r\n";
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    if (isset($_POST['aggiungi_mese']) || isset($_POST['conferma_mese'])) {
        $inputMese = array_map(static fn (mixed $v): string => (string) (peepTesto($v) ?? ''), array_intersect_key(
            $_POST,
            array_flip(['anno', 'mese', 'foi_nuovo', 'foi_attuale'])
        ));
        // ricontrollato anche alla conferma: un secondo invio trova il mese già aggiunto
        $esitoMese = peepValidaNuovoMeseIstat($inputMese, peepIstatRiferimento());
        $erroriMese = $esitoMese['errori'];
        if ($esitoMese['dati'] !== null && isset($_POST['conferma_mese'])) {
            $d = $esitoMese['dati'];
            $attuali = array_map(
                static fn (array $r): array => ['anno' => (int) $r['anno'], 'mese' => (int) $r['mese'], 'indice' => (float) $r['indice']],
                array_reverse(peepIndiciIstat(PHP_INT_MAX))
            );
            peepSostituisciIstat(peepRicalcolaIstat($attuali, $d['anno'], $d['mese'], $d['fattore']));
            Settings::set('PEEP_ISTAT_FOI', (string) $d['foi_nuovo']);
            Settings::set('PEEP_ISTAT_FOI_MESE', sprintf('%04d-%02d', $d['anno'], $d['mese']));
            header('Location: ' . $pagina . '?mese_aggiunto=' . sprintf('%02d/%04d', $d['mese'], $d['anno']));
            exit;
        }
        $nuovoMese = $esitoMese['dati'];
    } elseif (isset($_POST['conferma'])) {
        $anteprima = $_SESSION['peep_istat'] ?? null;
        $token = is_string($_POST['token'] ?? null) ? $_POST['token'] : '';
        if (!is_array($anteprima) || !hash_equals((string) ($anteprima['token'] ?? ''), $token)) {
            $messaggio = 'Anteprima scaduta o già usata: ricarica il file.';
            $tipoMsg = 'danger';
        } else {
            /** @var list<array{anno: int, mese: int, indice: float}> $righe */
            $righe = $anteprima['righe'];
        }
        if (isset($righe) && ($anteprima['mancanti'] ?? []) !== [] && !isset($_POST['conferma_mancanti'])) {
            $messaggio = 'Il file non copre i mesi di convenzione di alcuni comparti: spunta la conferma per procedere comunque.';
            $tipoMsg = 'danger';
            $riproponi = true;
            unset($righe);
        }
        if (isset($righe)) {
            peepSostituisciIstat($righe);
            unset($_SESSION['peep_istat']);
            header('Location: ' . $pagina . '?importati=' . count($righe));
            exit;
        }
    } elseif (isset($_POST['annulla'])) {
        unset($_SESSION['peep_istat']);
    } else {
        $upload = uploadFile('csv');
        if ($upload === null) {
            $errori[] = 'Seleziona un file CSV.';
        } elseif ($upload['errore'] !== null) {
            $errori[] = $upload['errore'];
        } elseif ((int) filesize($upload['path']) > PEEP_ISTAT_MAX_BYTES) {
            $errori[] = 'File troppo grande (massimo 1 MB).';
        } else {
            $esito = peepParseIstatCsv((string) file_get_contents($upload['path']));
            $errori = $esito['errori'];
            if ($errori === []) {
                $_SESSION['peep_istat'] = [
                    'token'    => bin2hex(random_bytes(16)),
                    'righe'    => $esito['righe'],
                    'mancanti' => peepMesiConvenzioneMancanti($esito['righe'], peepComparti()),
                ];
            }
        }
    }
}

if (isset($_GET['importati'])) {
    $messaggio = 'Coefficienti sostituiti: ' . (int) $_GET['importati'] . ' righe.';
}
$meseAggiunto = is_string($_GET['mese_aggiunto'] ?? null) && preg_match('#^\d{2}/\d{4}$#', $_GET['mese_aggiunto']) === 1
    ? $_GET['mese_aggiunto'] : null;
if ($meseAggiunto !== null) {
    $messaggio = 'Mese ' . $meseAggiunto . ' aggiunto: tutti i coefficienti sono stati riportati al nuovo mese di riferimento.';
}

$anteprima = $_SERVER['REQUEST_METHOD'] === 'POST' && ($riproponi || (!isset($_POST['conferma']) && $errori === [])) && isset($_SESSION['peep_istat']['righe'])
    ? $_SESSION['peep_istat']
    : null;
$riferimento = peepIstatRiferimento();
$totale = peepIndiciIstatTotale();
$ultimi = peepIndiciIstat(24);

// Proposta per il form: mese successivo al riferimento e, se noto, il suo indice FOI
$proposta = ['anno' => '', 'mese' => '', 'foi_nuovo' => '', 'foi_attuale' => ''];
if ($riferimento !== null) {
    $successivo = $riferimento['anno'] * 12 + $riferimento['mese']; // (mese - 1) + 1
    $proposta['anno'] = (string) intdiv($successivo, 12);
    $proposta['mese'] = (string) ($successivo % 12 + 1);
    if (Settings::get('PEEP_ISTAT_FOI_MESE') === sprintf('%04d-%02d', $riferimento['anno'], $riferimento['mese'])) {
        $proposta['foi_attuale'] = str_replace('.', ',', (string) Settings::get('PEEP_ISTAT_FOI', ''));
    }
}
$valoriMese = $inputMese + $proposta;

$isAdmin = true;
$pageTitle = 'PEEP – Coefficienti ISTAT';
include __DIR__ . '/../layout/header.php';

$meseAnno = static fn (int $anno, int $mese): string => sprintf('%02d/%04d', $mese, $anno);
?>

<nav aria-label="breadcrumb" class="mb-3">
  <ol class="breadcrumb">
    <li class="breadcrumb-item"><a href="<?= APP_URL ?>/admin/dashboard.php">Dashboard</a></li>
    <li class="breadcrumb-item active">PEEP – Coefficienti ISTAT</li>
  </ol>
</nav>

<h2 class="h4 fw-bold mb-3">🏘 Aree PEEP</h2>
<?php peepSchede('peep_istat.php'); ?>
<?php peepAvviso($messaggio, $tipoMsg); ?>

<?php if ($riferimento === null): ?>
  <div class="alert alert-danger">Nessun mese di riferimento (coefficiente 1): gli oneri non vengono rivalutati. Importa i coefficienti.</div>
<?php else: ?>
  <div class="alert alert-info">
    Coefficienti aggiornati a <strong><?= $meseAnno($riferimento['anno'], $riferimento['mese']) ?></strong>
    (<?= $totale ?> mesi in archivio).
  </div>
<?php endif; ?>

<?php if ($nuovoMese !== null): ?>
  <div class="card mb-4 border-warning">
    <div class="card-header bg-warning-subtle">Riepilogo: aggiunta di <?= $meseAnno($nuovoMese['anno'], $nuovoMese['mese']) ?></div>
    <div class="card-body">
      <p class="mb-2">
        Indice FOI <?= $meseAnno($nuovoMese['anno'], $nuovoMese['mese']) ?>: <strong><?= htmlspecialchars(formattaImporto($nuovoMese['foi_nuovo'], 1)) ?></strong>
        · indice FOI <?= $riferimento !== null ? $meseAnno($riferimento['anno'], $riferimento['mese']) : '' ?>: <strong><?= htmlspecialchars(formattaImporto($nuovoMese['foi_attuale'], 1)) ?></strong>
        · variazione <strong><?= ($nuovoMese['fattore'] >= 1 ? '+' : '') . htmlspecialchars(formattaImporto(($nuovoMese['fattore'] - 1) * 100, 2)) ?>%</strong>
      </p>
      <p class="mb-3">Confermando, tutti i <?= $totale ?> coefficienti vengono moltiplicati per
        <strong><?= htmlspecialchars(formattaImporto($nuovoMese['fattore'], 6)) ?></strong> e
        <?= $meseAnno($nuovoMese['anno'], $nuovoMese['mese']) ?> diventa il mese di riferimento (coefficiente 1).
        Gli importi del simulatore cambiano subito.</p>
      <form method="post" action="<?= $pagina ?>" class="d-flex gap-2">
        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
        <?php foreach (['anno', 'mese', 'foi_nuovo', 'foi_attuale'] as $campo): ?>
          <input type="hidden" name="<?= $campo ?>" value="<?= htmlspecialchars($valoriMese[$campo]) ?>">
        <?php endforeach; ?>
        <button type="submit" name="conferma_mese" value="1" class="btn btn-warning">Conferma e aggiorna i coefficienti</button>
        <a href="<?= $pagina ?>" class="btn btn-outline-secondary">Annulla</a>
      </form>
    </div>
  </div>
<?php endif; ?>

<?php if ($anteprima !== null):
    $righe = $anteprima['righe'];
    $rif = array_values(array_filter($righe, static fn (array $r): bool => abs($r['indice'] - 1.0) < 1e-9));
    $date = array_map(static fn (array $r): int => $r['anno'] * 100 + $r['mese'], $righe) ?: [0];
    $primo = min($date);
    $ultimo = max($date);
    $mesiRif = $rif === [] ? '—' : $meseAnno($rif[0]['anno'], $rif[0]['mese']);
?>
  <div class="card mb-4 border-warning">
    <div class="card-header bg-warning-subtle">Anteprima import</div>
    <div class="card-body">
      <p class="mb-2"><strong><?= count($righe) ?></strong> righe valide, da
        <?= $meseAnno(intdiv($primo, 100), $primo % 100) ?> a <?= $meseAnno(intdiv($ultimo, 100), $ultimo % 100) ?>;
        mese di riferimento <?= $mesiRif ?>.</p>
      <p class="text-danger mb-3">La conferma sostituisce tutti i <?= $totale ?> coefficienti attuali.</p>
      <?php $mancanti = $anteprima['mancanti'] ?? []; if ($mancanti): ?>
        <div class="alert alert-danger">
          <strong>Il file non contiene il mese di convenzione di <?= count($mancanti) ?> comparti.</strong>
          Per questi gli oneri non verrebbero rivalutati e il riscatto risulterebbe più alto:
          <?= htmlspecialchars(implode(', ', $mancanti)) ?>.
        </div>
      <?php endif; ?>
      <form method="post" action="<?= $pagina ?>" class="d-flex gap-2">
        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
        <input type="hidden" name="token" value="<?= htmlspecialchars((string) $anteprima['token']) ?>">
        <?php if ($mancanti): ?>
          <div class="form-check align-self-center me-2">
            <input class="form-check-input" type="checkbox" id="conferma_mancanti" name="conferma_mancanti" value="1">
            <label class="form-check-label" for="conferma_mancanti">Procedi comunque</label>
          </div>
        <?php endif; ?>
        <button type="submit" name="conferma" value="1" class="btn btn-warning">Conferma sostituzione</button>
        <button type="submit" name="annulla" value="1" class="btn btn-outline-secondary">Annulla</button>
      </form>
    </div>
  </div>
<?php endif; ?>

<div class="row g-4">
  <div class="col-lg-5">
    <div class="card mb-4">
      <div class="card-header">➕ Aggiungi il nuovo mese</div>
      <div class="card-body">
        <?php if ($erroriMese): ?>
          <div class="alert alert-danger"><ul class="mb-0">
            <?php foreach ($erroriMese as $e): ?><li><?= htmlspecialchars($e) ?></li><?php endforeach; ?>
          </ul></div>
        <?php endif; ?>
        <?php if ($riferimento === null): ?>
          <p class="text-muted mb-0">Disponibile dopo aver importato la tabella completa dei coefficienti (sotto).</p>
        <?php else: ?>
        <form method="post" action="<?= $pagina ?>">
          <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
          <div class="row g-2 mb-3">
            <div class="col-4">
              <label class="form-label fw-semibold" for="mese">Mese</label>
              <input class="form-control" id="mese" name="mese" inputmode="numeric" required value="<?= htmlspecialchars($valoriMese['mese']) ?>">
            </div>
            <div class="col-8">
              <label class="form-label fw-semibold" for="anno">Anno</label>
              <input class="form-control" id="anno" name="anno" inputmode="numeric" required value="<?= htmlspecialchars($valoriMese['anno']) ?>">
            </div>
          </div>
          <div class="mb-3">
            <label class="form-label fw-semibold" for="foi_nuovo">Indice FOI del nuovo mese</label>
            <input class="form-control" id="foi_nuovo" name="foi_nuovo" inputmode="decimal" required value="<?= htmlspecialchars($valoriMese['foi_nuovo']) ?>">
          </div>
          <div class="mb-3">
            <label class="form-label fw-semibold" for="foi_attuale">Indice FOI di <?= $meseAnno($riferimento['anno'], $riferimento['mese']) ?> (mese di riferimento attuale)</label>
            <input class="form-control" id="foi_attuale" name="foi_attuale" inputmode="decimal" required value="<?= htmlspecialchars($valoriMese['foi_attuale']) ?>">
            <div class="form-text">
              Indici FOI senza tabacchi, dati ufficiali ISTAT su
              <a href="https://rivaluta.istat.it/" target="_blank" rel="noopener noreferrer">rivaluta.istat.it</a>.
              I due indici devono essere sulla stessa base (dal 2026 è 2025=100).
              Il programma ricorda l'indice dell'ultimo mese inserito: dal mese successivo questo campo è già compilato.
            </div>
          </div>
          <button type="submit" name="aggiungi_mese" value="1" class="btn btn-primary">Mostra il riepilogo</button>
        </form>
        <?php endif; ?>
      </div>
    </div>

    <details class="card"<?= ($errori || $riferimento === null) ? ' open' : '' ?>>
      <summary class="card-header">📤 Avanzate: importa la tabella completa (CSV)</summary>
      <div class="card-body">
        <?php if ($errori): ?>
          <div class="alert alert-danger"><ul class="mb-0">
            <?php foreach (array_slice($errori, 0, 20) as $e): ?><li><?= htmlspecialchars($e) ?></li><?php endforeach; ?>
            <?php if (count($errori) > 20): ?><li>… altri <?= count($errori) - 20 ?> errori</li><?php endif; ?>
          </ul></div>
        <?php endif; ?>
        <form method="post" action="<?= $pagina ?>" enctype="multipart/form-data"
              data-chunk-upload="<?= APP_URL ?>/admin/upload_chunk.php">
          <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
          <div class="mb-3">
            <label class="form-label fw-semibold" for="csv">File CSV</label>
            <input class="form-control" type="file" id="csv" name="csv" accept=".csv,text/csv,text/plain" required>
            <div class="form-text">
              Colonne <code>anno;mese;coefficiente</code>, intestazione facoltativa, decimale con la virgola.
              Il coefficiente è la rivalutazione dal mese all'ultimo mese disponibile, che vale 1.
            </div>
          </div>
          <button type="submit" name="carica" value="1" class="btn btn-primary">Carica e mostra anteprima</button>
        </form>
        <div class="mt-3">
          <a href="<?= $pagina ?>?esporta=1">⬇ Scarica i coefficienti attuali (CSV)</a>
        </div>
      </div>
    </details>
  </div>
  <div class="col-lg-7">
    <div class="card">
      <div class="card-header">Ultimi 24 mesi</div>
      <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
          <thead><tr><th class="ps-3">Mese</th><th class="text-end pe-3">Coefficiente</th></tr></thead>
          <tbody>
            <?php foreach ($ultimi as $r): ?>
              <tr>
                <td class="ps-3"><?= $meseAnno((int) $r['anno'], (int) $r['mese']) ?></td>
                <td class="text-end pe-3"><?= formattaImporto((float) $r['indice'], 6) ?></td>
              </tr>
            <?php endforeach; ?>
            <?php if (!$ultimi): ?><tr><td colspan="2" class="text-center text-muted py-4">Nessun coefficiente.</td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/../layout/footer.php'; ?>
