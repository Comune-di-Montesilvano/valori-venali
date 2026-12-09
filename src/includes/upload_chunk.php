<?php
/**
 * Upload a pezzi: il reverse proxy di produzione accetta richieste fino a 1 MB,
 * quindi il browser (js/upload-chunk.js) divide i file in pezzi da 512 KB e li
 * manda ad admin/upload_chunk.php; il form poi invia solo l'id del caricamento
 * e il server ricompone il file (uploadFile()).
 *
 * I pezzi stanno in sys_get_temp_dir() (tmpfs nel compose), in una cartella
 * derivata da sessione + id: un'altra sessione non può né leggerli né scriverci.
 */

const CHUNK_BYTES = 524288;            // dimensione inviata dal browser
const CHUNK_MAX_BYTES = 921600;        // 900 KB: sotto 1 MB anche con l'overhead multipart
const CHUNK_MAX_PARTI = 64;
const CHUNK_MAX_TOTALE = 26214400;     // 25 MB, come post_max_size
const CHUNK_TTL = 3600;                // caricamenti abbandonati rimossi dopo un'ora

function chunkIdValido(mixed $id): bool
{
    return is_string($id) && preg_match('/^[0-9a-f]{32}$/', $id) === 1;
}

function chunkCartella(string $base, string $sessione, string $uploadId): string
{
    return $base . '/vv-chunk-' . hash('sha256', $sessione . '|' . $uploadId);
}

/**
 * Salva il pezzo $indice (da 0) di $totale; null se ok, altrimenti l'errore.
 */
function chunkSalva(string $cartella, int $indice, int $totale, string $tmpFile, int $dimensione): ?string
{
    if ($totale < 1 || $totale > CHUNK_MAX_PARTI || $indice < 0 || $indice >= $totale) {
        return 'Numero di pezzi non valido.';
    }
    if ($dimensione < 1 || $dimensione > CHUNK_MAX_BYTES) {
        return 'Pezzo di dimensione non valida.';
    }
    if (!is_dir($cartella) && !mkdir($cartella, 0700) && !is_dir($cartella)) {
        return 'Impossibile salvare il file sul server.';
    }
    $fileTotale = $cartella . '/totale';
    if (is_file($fileTotale)) {
        if ((int) file_get_contents($fileTotale) !== $totale) {
            return 'Caricamento incoerente: ricomincia.';
        }
    } else {
        file_put_contents($fileTotale, (string) $totale);
    }
    $destinazione = sprintf('%s/%04d.part', $cartella, $indice);
    $spostato = is_uploaded_file($tmpFile) ? move_uploaded_file($tmpFile, $destinazione) : rename($tmpFile, $destinazione);

    return $spostato ? null : 'Impossibile salvare il file sul server.';
}

/**
 * Ricompone i pezzi in $destinazione e rimuove la cartella; null se ok.
 */
function chunkAssembla(string $cartella, int $totale, string $destinazione, int $maxTotale): ?string
{
    try {
        if (!is_dir($cartella) || (int) @file_get_contents($cartella . '/totale') !== $totale) {
            return 'Caricamento non trovato o incompleto: ricarica il file.';
        }
        $dimensione = 0;
        for ($i = 0; $i < $totale; $i++) {
            $pezzo = sprintf('%s/%04d.part', $cartella, $i);
            if (!is_file($pezzo)) {
                return 'Caricamento incompleto: ricarica il file.';
            }
            $dimensione += (int) filesize($pezzo);
        }
        if ($dimensione > $maxTotale) {
            return 'File troppo grande.';
        }
        $out = fopen($destinazione, 'wb');
        if ($out === false) {
            return 'Impossibile ricomporre il file sul server.';
        }
        for ($i = 0; $i < $totale; $i++) {
            $in = fopen(sprintf('%s/%04d.part', $cartella, $i), 'rb');
            if ($in !== false) {
                stream_copy_to_stream($in, $out);
                fclose($in);
            }
        }
        fclose($out);

        return null;
    } finally {
        chunkRimuovi($cartella);
    }
}

function chunkRimuovi(string $cartella): void
{
    if (!is_dir($cartella)) {
        return;
    }
    foreach (glob($cartella . '/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($cartella);
}

/** Rimuove i caricamenti iniziati e mai completati */
function chunkPulisciVecchi(string $base, int $ttl, int $ora): void
{
    foreach (glob($base . '/vv-chunk-*', GLOB_ONLYDIR) ?: [] as $cartella) {
        if ($ora - (int) filemtime($cartella) > $ttl) {
            chunkRimuovi($cartella);
        }
    }
}

/**
 * File inviato nel campo $campo: upload diretto oppure ricomposto dai pezzi
 * (campi upload_id, upload_parti, upload_nome messi dallo script). null se
 * nessun file; 'errore' valorizzato se il file c'è ma non si può usare.
 * Il file ricomposto viene cancellato a fine richiesta.
 *
 * @return array{path: string, nome: string, errore: ?string}|null
 */
function uploadFile(string $campo): ?array
{
    $file = $_FILES[$campo] ?? null;
    if (is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $errore = match ($file['error']) {
            UPLOAD_ERR_OK                           => null,
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'File troppo grande.',
            default                                 => 'Caricamento del file non riuscito.',
        };

        return ['path' => (string) $file['tmp_name'], 'nome' => (string) $file['name'], 'errore' => $errore];
    }

    $id = $_POST['upload_id'] ?? null;
    if (!chunkIdValido($id)) {
        return null;
    }
    $destinazione = (string) tempnam(sys_get_temp_dir(), 'vv-upload-');
    register_shutdown_function(static function () use ($destinazione): void {
        @unlink($destinazione);
    });
    $errore = chunkAssembla(
        chunkCartella(sys_get_temp_dir(), session_id() ?: '', $id),
        (int) ($_POST['upload_parti'] ?? 0),
        $destinazione,
        CHUNK_MAX_TOTALE
    );
    $nome = is_string($_POST['upload_nome'] ?? null) ? basename($_POST['upload_nome']) : '';

    return ['path' => $destinazione, 'nome' => $nome, 'errore' => $errore];
}
