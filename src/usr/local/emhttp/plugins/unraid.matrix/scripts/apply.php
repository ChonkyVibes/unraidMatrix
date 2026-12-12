#!/usr/bin/php
<?php
/* Matrix Login: apply the saved settings (apply/boot) or put the stock login page back (restore). */
require_once __DIR__ . '/../include/render.php';

$mode = $argv[1] ?? 'apply';
$result = $mode === 'restore' ? um_restore() : um_apply(um_config());
um_remember($result);
echo $result[1], "\n";
exec('logger -t ' . UM_NAME . ' ' . escapeshellarg($result[1]));
exit($result[0] ? 0 : 1);
