<?php
/* Matrix Login: shows a theme with the settings-page values (saved or not). Nothing is written. */
require_once __DIR__ . '/include/render.php';

$fields = array_merge(['THEME', 'SERVER_NAME', 'SUBTITLE'], UM_COLORS);
$c = um_config(array_intersect_key($_GET, array_flip($fields)));
$html = um_theme_html($c);
if ($html === null) { http_response_code(404); exit('Theme not found.'); }

// What the theme's HTML expects from Unraid's login logic, for a logged-out visitor.
$var = (@parse_ini_file('/var/local/emhttp/var.ini') ?: []) + ['mdColor' => 'green-on'];
$error = '';
$twoFactorRequired = false;
$token = '';
if (!function_exists('_')) { function _($s) { return $s; } }
if (!function_exists('autov')) { function autov($f) { echo $f; } }

$banner = '<div style="position:fixed;top:0;left:0;right:0;z-index:99999;padding:6px;text-align:center;'
    . 'font:600 13px sans-serif;background:rgba(0,0,0,.75);color:#fff">PREVIEW &middot; not saved &middot; '
    . 'the login form is switched off here</div>'
    . '<script>document.addEventListener("submit",function(e){e.preventDefault()},true)</script>';
$html = preg_replace('#</body>#i', $banner . '</body>', $html, 1);

header('Cache-Control: no-store');
eval('?>' . $html);
