<?php
/* Test harness: stands in for Unraid's local_prepend.php CSRF check on POSTs.
 * Older Unraid versions reject with an empty 200, which is what we copy here.
 * Also copies nginx's behaviour with multipart uploads (they fail with a 500). */
// Unraid's nginx login check (auth_request) stalls on multipart uploads and nginx answers 500.
if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'multipart/form-data') === 0) { http_response_code(500); exit('<html><body><h1>500 Internal Server Error</h1></body></html>'); }
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && basename($_SERVER['SCRIPT_NAME']) !== 'update.php') {
    if (($_POST['csrf_token'] ?? null) !== 'TESTTOKEN') exit;
    unset($_POST['csrf_token']);
}
