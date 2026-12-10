<?php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/settings.php';
if (PEEP_ENABLED) {
    require_once __DIR__ . '/../includes/peep_db.php';
}

requireAuth();

$message = '';
$error = '';

// Assicuriamoci che la cartella uploads esista
$uploadsDir = ROOT_PATH . '/uploads';
if (!is_dir($uploadsDir)) {
    mkdir($uploadsDir, 0755, true);
}

// Estensioni ammesse per logo e favicon: il file finisce in /uploads, servito
// da Apache. Mai l'estensione scelta dal client (logo.php = esecuzione codice).
// SVG escluso: può contenere script.
const UPLOAD_EXT_LOGO    = ['png', 'jpg', 'jpeg', 'webp'];
const UPLOAD_EXT_FAVICON = ['png', 'ico'];

/**
 * @param array{name: string, tmp_name: string} $file    voce di $_FILES
 * @param list<string>                         $allowed estensioni ammesse
 */
function uploadExt(array $file, array $allowed): ?string {
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, $allowed, true)) {
        return null;
    }
    // Il contenuto deve essere davvero un'immagine (ico: getimagesize lo riconosce)
    return @getimagesize($file['tmp_name']) !== false ? $ext : null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    // Gestione Logo
    if (isset($_FILES['logo']) && $_FILES['logo']['error'] === UPLOAD_ERR_OK) {
        $ext = uploadExt($_FILES['logo'], UPLOAD_EXT_LOGO);
        $newName = 'logo.' . $ext;
        if ($ext === null) {
            $error = 'Formato logo non ammesso (PNG, JPG o WebP).';
        } elseif (move_uploaded_file($_FILES['logo']['tmp_name'], $uploadsDir . '/' . $newName)) {
            Settings::set('logo_path', $newName);
            $message = 'Impostazioni aggiornate con successo.';
        } else {
            $error = 'Errore durante il caricamento del logo.';
        }
    }

    // Gestione Favicon
    if (isset($_FILES['favicon']) && $_FILES['favicon']['error'] === UPLOAD_ERR_OK) {
        $ext = uploadExt($_FILES['favicon'], UPLOAD_EXT_FAVICON);
        $newName = 'favicon.' . $ext;
        if ($ext === null) {
            $error = 'Formato favicon non ammesso (PNG o ICO).';
        } elseif (move_uploaded_file($_FILES['favicon']['tmp_name'], $uploadsDir . '/' . $newName)) {
            Settings::set('favicon_path', $newName);
            $message = 'Impostazioni aggiornate con successo.';
        } else {
            $error = 'Errore durante il caricamento della favicon.';
        }
    }
    
    // Parametri del modulo PEEP
    if (PEEP_ENABLED && isset($_POST['peep_parametri'])) {
        $esito = peepValidaParametri(
            $_POST,
            array_map('intval', array_column(DB::query('SELECT id_destinazione FROM omi_destinazione_urbanistica'), 'id_destinazione')),
            array_map('intval', array_column(DB::query('SELECT id_coefficiente FROM omi_abbattimenti'), 'id_coefficiente'))
        );
        if ($esito['errori'] === []) {
            foreach ($esito['dati'] as $chiave => $valore) {
                Settings::set($chiave, $valore);
            }
        } else {
            $error = implode(' ', $esito['errori']);
        }
    }

    // Ricarica per vedere i cambiamenti
    if (!$error) {
        header('Location: ' . APP_URL . '/admin/impostazioni.php?success=1');
        exit;
    }
}

if (isset($_GET['success'])) {
    $message = 'Impostazioni aggiornate con successo.';
}

$currentLogo = Settings::get('logo_path');
$peepDestinazioni = $peepAbbattimenti = [];
$peepDestinazione = $peepAbbattimento = $peepDiritti = '';
if (PEEP_ENABLED) {
    $peepDestinazioni = DB::query('SELECT id_destinazione, destinazione, coefficiente_destinazione FROM omi_destinazione_urbanistica ORDER BY destinazione');
    $peepAbbattimenti = DB::query('SELECT id_coefficiente, descrizione, valore FROM omi_abbattimenti ORDER BY valore DESC');
    $peepDestinazione = (string) Settings::get('PEEP_ID_DESTINAZIONE', PEEP_DEFAULT_ID_DESTINAZIONE);
    $peepAbbattimento = (string) Settings::get('PEEP_ID_ABBATTIMENTO', PEEP_DEFAULT_ID_ABBATTIMENTO);
    $peepDiritti = str_replace('.', ',', (string) arrotondaImporto(peepImportoDiritti())); // senza separatore delle migliaia: si rilegge
    if (isset($_POST['peep_parametri']) && $error) {
        // dopo un errore il form ripropone quello che l'utente ha scritto, non i valori salvati
        $peepDestinazione = (string) (peepTesto($_POST['destinazione'] ?? '') ?? '');
        $peepAbbattimento = (string) (peepTesto($_POST['abbattimento'] ?? '') ?? '');
        $peepDiritti = (string) (peepTesto($_POST['diritti'] ?? '') ?? '');
    }
}
$peepDestinazioneMancante = PEEP_ENABLED
    && !in_array($peepDestinazione, array_map(static fn (array $d): string => (string) $d['id_destinazione'], $peepDestinazioni), true);
$currentFavicon = Settings::get('favicon_path');

$isAdmin   = true;
$pageTitle = 'Impostazioni Sito';
include __DIR__ . '/../layout/header.php';
?>

<div class="d-flex align-items-center justify-content-between mb-4">
  <h2 class="h4 fw-bold mb-0">🛠 Impostazioni Sito</h2>
    <a href="<?= APP_URL ?>/admin/dashboard.php" class="btn btn-outline-secondary btn-sm">
        ⬅ Torna alla Dashboard
    </a>
</div>

<?php if ($message): ?>
  <div class="alert alert-success alert-dismissible fade show" role="alert">
    ✅ <?= htmlspecialchars($message) ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
  </div>
<?php endif; ?>

<?php if ($error): ?>
  <div class="alert alert-danger alert-dismissible fade show" role="alert">
    ⚠️ <?= htmlspecialchars($error) ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
  </div>
<?php endif; ?>

<div class="row g-4">
  <div class="col-lg-8">
    <div class="card">
      <div class="card-header">🖼 Personalizzazione Logo e Favicon</div>
      <div class="card-body p-4">
        <form method="post" enctype="multipart/form-data">
          <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
          
          <div class="mb-4">
            <label class="form-label fw-bold">Logo Istituzionale</label>
            <div class="d-flex align-items-center gap-4 mb-3 p-3 bg-light rounded border">
                <div class="text-center">
                    <div class="small text-muted mb-2">Anteprima Corrente</div>
                    <?php if ($currentLogo): ?>
                        <img src="<?= APP_URL ?>/uploads/<?= htmlspecialchars($currentLogo) ?>" alt="Logo" style="max-height: 80px; width: auto;" class="img-thumbnail">
                    <?php else: ?>
                        <div class="bg-secondary text-white rounded d-flex align-items-center justify-content-center" style="width: 80px; height: 80px; font-size: 2rem;">🏗️</div>
                    <?php endif; ?>
                </div>
                <div class="flex-grow-1">
                    <input type="file" name="logo" class="form-control" accept="image/png,image/jpeg,image/webp">
                    <div class="form-text mt-2">
                        Formati consigliati: <strong>PNG, SVG</strong>.<br>
                        Altezza ottimale: 48-64px.
                    </div>
                </div>
            </div>
          </div>

          <div class="mb-4">
            <label class="form-label fw-bold">Favicon (Icona Browser)</label>
            <div class="d-flex align-items-center gap-4 mb-3 p-3 bg-light rounded border">
                <div class="text-center">
                    <div class="small text-muted mb-2">Anteprima</div>
                    <?php if ($currentFavicon): ?>
                        <img src="<?= APP_URL ?>/uploads/<?= htmlspecialchars($currentFavicon) ?>" alt="Favicon" style="width: 32px; height: 32px;" class="img-thumbnail">
                    <?php else: ?>
                        <div class="bg-secondary text-white rounded d-flex align-items-center justify-content-center" style="width: 32px; height: 32px; font-size: 1rem;">📄</div>
                    <?php endif; ?>
                </div>
                <div class="flex-grow-1">
                    <input type="file" name="favicon" class="form-control" accept="image/png,image/x-icon,image/vnd.microsoft.icon">
                    <div class="form-text mt-2">
                        Formati consigliati: <strong>ICO, PNG (32x32)</strong>.
                    </div>
                </div>
            </div>
          </div>

          <div class="d-grid gap-2">
            <button type="submit" class="btn btn-primary btn-lg">
              💾 Salva Impostazioni
            </button>
          </div>

        </form>
      </div>
    </div>
  </div>

  <div class="col-lg-4">
    <div class="card bg-light border-0">
      <div class="card-body p-4">
        <h5 class="fw-bold mb-3">ℹ️ Istruzioni</h5>
        <p class="small text-muted">
            Queste impostazioni permettono di personalizzare l'aspetto visivo dell'applicazione per adattarla all'ente istituzionale di riferimento.
        </p>
        <ul class="small text-muted ps-3">
            <li class="mb-2"><strong>Logo:</strong> Viene visualizzato nell'intestazione di ogni pagina e nei documenti di stampa.</li>
            <li class="mb-2"><strong>Favicon:</strong> È la piccola icona che appare nelle schede del browser e nei segnalibri.</li>
        </ul>
        <div class="alert alert-info py-2 px-3 small mt-3">
            <strong>Nota:</strong> I file caricati sovrascriveranno quelli precedenti. Assicurati che le immagini abbiano uno sfondo trasparente per un miglior risultato estetico.
        </div>
      </div>
    </div>
  </div>
</div>

<?php if (PEEP_ENABLED): ?>
<div class="row g-4 mt-1">
  <div class="col-lg-8">
    <div class="card">
      <div class="card-header">🏘 Parametri aree PEEP</div>
      <div class="card-body p-4">
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
          <div class="mb-3">
            <label class="form-label fw-bold" for="peep_destinazione">Destinazione provvisoria per i comparti senza zona PRG</label>
            <div class="form-text mt-0 mb-2">Il valore dell'area usa la zona PRG indicata nella scheda di ogni comparto; questa vale solo per quelli che non ce l'hanno ancora.</div>
            <?php if ($peepDestinazioneMancante): ?>
              <div class="alert alert-danger py-2 small">La destinazione impostata (id <?= htmlspecialchars($peepDestinazione) ?>) non esiste più: l'API PEEP risponde senza valore OMI. Scegline una e salva.</div>
            <?php endif; ?>
            <select class="form-select" id="peep_destinazione" name="destinazione">
              <?php if ($peepDestinazioneMancante): ?>
                <option value="" selected>— scegli —</option>
              <?php endif; ?>
              <?php foreach ($peepDestinazioni as $d): ?>
                <option value="<?= (int) $d['id_destinazione'] ?>" <?= (string) $d['id_destinazione'] === $peepDestinazione ? 'selected' : '' ?>>
                  <?= htmlspecialchars($d['destinazione']) ?> (coeff. <?= htmlspecialchars(formattaImporto((float) $d['coefficiente_destinazione'], 4)) ?>)
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="mb-3">
            <label class="form-label fw-bold" for="peep_abbattimento">Coefficiente di abbattimento</label>
            <select class="form-select" id="peep_abbattimento" name="abbattimento">
              <option value="0" <?= $peepAbbattimento === '0' ? 'selected' : '' ?>>Nessuno (1)</option>
              <?php foreach ($peepAbbattimenti as $a): ?>
                <option value="<?= (int) $a['id_coefficiente'] ?>" <?= (string) $a['id_coefficiente'] === $peepAbbattimento ? 'selected' : '' ?>>
                  <?= htmlspecialchars($a['descrizione']) ?> (<?= htmlspecialchars(formattaImporto((float) $a['valore'], 4)) ?>)
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="mb-4">
            <label class="form-label fw-bold" for="peep_diritti">Diritti di istruttoria (€)</label>
            <input class="form-control" id="peep_diritti" name="diritti" inputmode="decimal" value="<?= htmlspecialchars($peepDiritti) ?>">
            <div class="form-text">Aggiunti dal simulatore del sito al corrispettivo da versare</div>
          </div>
          <button type="submit" name="peep_parametri" value="1" class="btn btn-primary">Salva parametri PEEP</button>
        </form>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../layout/footer.php'; ?>
