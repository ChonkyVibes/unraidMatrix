<?php
/* Matrix Login: upload or remove the logo / background image (stored on the flash drive).
 * Only reachable when logged in to the webGUI; Unraid checks the csrf_token on every POST. */
require_once __DIR__ . '/include/render.php';
header('Content-Type: application/json');

function um_reply(bool $ok, string $msg = '', int $code = 200): void {
    http_response_code($code);
    echo json_encode(['ok' => $ok, 'error' => $ok ? null : $msg]);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') um_reply(false, 'POST only.', 405);
$kind = $_POST['kind'] ?? '';
if (!isset(UM_IMAGES[$kind])) um_reply(false, 'Unknown image.', 400);

if (($_POST['action'] ?? '') === 'remove') {
    um_remove_image($kind);
    um_reply(true);
}

$file = $_FILES['image'] ?? null;
if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
    $tooBig = in_array($file['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
    um_reply(false, $tooBig ? 'Too big for the server upload limit.' : 'No image received.', 400);
}
$err = um_store_image($kind, $file['tmp_name'], (int)$file['size']);
$err ? um_reply(false, $err, 400) : um_reply(true);
