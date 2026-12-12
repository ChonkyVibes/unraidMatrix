<?php
/* Test harness: cut-down copy of Unraid's update.php. Merges the POSTed keys into the
 * .cfg, then runs #command with its #arg list. Never installed on a server. */
$file = getenv('UM_ROOT') . '/boot/config/plugins/' . $_POST['#file'];
$keys = is_file($file) ? (parse_ini_file($file) ?: []) : [];
foreach ($_POST as $k => $v) if ($k[0] != '#' && $k != 'csrf_token') $keys[$k] = $v;
$text = '';
foreach ($keys as $k => $v) $text .= "$k=\"$v\"\n";
@mkdir(dirname($file), 0777, true);
file_put_contents($file, $text);
$cmd = getenv('UM_ROOT') . '/usr/local/emhttp' . $_POST['#command'];
$args = $_POST['#arg'] ?? [];
ksort($args);
echo shell_exec('php ' . escapeshellarg($cmd) . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1');
