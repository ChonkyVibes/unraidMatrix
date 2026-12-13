<?php
/* Matrix Login: upload or remove the logo / background image (stored on the flash drive).
 * Only reachable when logged in to the webGUI; Unraid checks the csrf_token on every POST.
 *
 * The image arrives as a data: URL in an ordinary form POST, like Unraid's own banner upload
 * (FileUpload.php). Multipart file uploads stall in Unraid's nginx login check, so they're not used. */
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

$data = (string)($_POST['image'] ?? '');
if (!preg_match('#^data:image/(png|jpeg|webp|gif);base64,#', $data, $m)) um_reply(false, 'No image received.', 400);
$bin = base64_decode(substr($data, strlen($m[0])), true);
if ($bin === false || $bin === '') um_reply(false, "The image didn't arrive in one piece. Try again.", 400);

$tmp = tempnam(sys_get_temp_dir(), 'um-');
file_put_contents($tmp, $bin);
$err = um_store_image($kind, $tmp, strlen($bin));
@unlink($tmp);
$err ? um_reply(false, $err, 400) : um_reply(true);
