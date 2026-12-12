<?php
/* Test harness: stands in for Unraid's local_prepend.php CSRF check on POSTs.
 * Older Unraid versions reject with an empty 200, which is what we copy here. */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && basename($_SERVER['SCRIPT_NAME']) !== 'update.php') {
    if (($_POST['csrf_token'] ?? null) !== 'TESTTOKEN') exit;
    unset($_POST['csrf_token']);
}
