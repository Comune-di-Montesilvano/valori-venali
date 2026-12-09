<?php
/**
 * Riceve un pezzo di un file (vedi includes/upload_chunk.php e js/upload-chunk.js).
 * POST: csrf_token, upload_id (32 hex), indice, totale, chunk (file).
 */
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/upload_chunk.php';

requireAuth();

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['errore' => 'Metodo non ammesso.']);
    exit;
}
verifyCsrf();

chunkPulisciVecchi(sys_get_temp_dir(), CHUNK_TTL, time());

$id = $_POST['upload_id'] ?? null;
$indice = filter_var($_POST['indice'] ?? null, FILTER_VALIDATE_INT);
$totale = filter_var($_POST['totale'] ?? null, FILTER_VALIDATE_INT);
$file = $_FILES['chunk'] ?? null;

$errore = match (true) {
    !chunkIdValido($id) || $indice === false || $totale === false => 'Parametri non validi.',
    !is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK => 'Pezzo non ricevuto.',
    default => chunkSalva(
        chunkCartella(sys_get_temp_dir(), session_id() ?: '', (string) $id),
        (int) $indice,
        (int) $totale,
        (string) $file['tmp_name'],
        (int) $file['size']
    ),
};

http_response_code($errore === null ? 200 : 400);
echo json_encode(['errore' => $errore], JSON_UNESCAPED_UNICODE);
