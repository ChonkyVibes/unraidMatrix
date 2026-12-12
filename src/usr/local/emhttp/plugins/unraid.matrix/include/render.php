<?php
/* Matrix Login for Unraid: shared by the settings page, the preview and the apply script.
 *
 * How a theme is installed: Unraid's own login logic (the PHP block at the top of the
 * stock .login.php: sessions, password checks, lockouts) is kept exactly as this Unraid
 * version ships it, and only the HTML below it is swapped for the theme's. So login
 * security fixes in Unraid updates keep working with a theme on.
 */

const UM_NAME   = 'unraid.matrix';
const UM_THEMES = ['matrix' => 'Matrix rain', 'space' => 'Deep space', 'storm' => 'Thunderstorm', 'cyber' => 'Cyberpunk'];
const UM_COLORS = ['ACCENT_COLOR', 'NEBULA_COLOR', 'NEBULA2_COLOR', 'LIGHTNING_COLOR', 'GLOW_COLOR'];
const UM_MARKER = '/* unraid.matrix theme=';

// UM_ROOT lets the test suite run all of this against a fake filesystem.
function um_path(string $p): string { return (getenv('UM_ROOT') ?: '') . $p; }
function um_plugin_dir(): string   { return um_path('/usr/local/emhttp/plugins/' . UM_NAME); }
function um_cfg_file(): string     { return um_path('/boot/config/plugins/' . UM_NAME . '/' . UM_NAME . '.cfg'); }
function um_login_file(): string   { return um_path('/usr/local/emhttp/webGui/include/.login.php'); }
function um_stock_file(): string   { return um_path('/usr/local/emhttp/webGui/include/.login.unraid-matrix-stock.php'); }
function um_legacy_backup(): string { return um_path('/usr/local/emhttp/webGui/include/.login_backup.php'); } // old install.sh
function um_last_file(): string    { return um_path('/tmp/' . UM_NAME . '.last'); }

// ---------- settings ----------

function um_defaults(): array {
    return @parse_ini_file(um_plugin_dir() . '/default.cfg') ?: [];
}

function um_server_name(): string {
    $var = @parse_ini_file(um_path('/var/local/emhttp/var.ini')) ?: [];
    return $var['NAME'] ?? (gethostname() ?: 'Tower');
}

function um_clean_text($s, int $max): string {
    $s = preg_replace('/[\x00-\x1F\x7F"\\\\]/u', '', (string)$s) ?? '';  // no control chars; no " or \ (they break the .cfg)
    $s = trim($s);
    return function_exists('mb_substr') ? mb_substr($s, 0, $max, 'UTF-8') : substr($s, 0, $max);
}

/** Settings: defaults, then the saved .cfg, then $override (e.g. the preview's unsaved form), all cleaned. */
function um_config(array $override = []): array {
    $d = um_defaults();
    $c = array_merge($d, @parse_ini_file(um_cfg_file()) ?: [], $override);
    $c['ENABLED'] = ($c['ENABLED'] ?? 'yes') === 'no' ? 'no' : 'yes';
    if (!isset(UM_THEMES[$c['THEME'] ?? ''])) $c['THEME'] = 'matrix';
    foreach (UM_COLORS as $k) {
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $c[$k] ?? '')) $c[$k] = $d[$k] ?? '#00ff41';
        $c[$k] = strtolower($c[$k]);
    }
    $c['SERVER_NAME'] = um_clean_text($c['SERVER_NAME'] ?? '', 40);
    $c['SUBTITLE']    = um_clean_text($c['SUBTITLE'] ?? '', 80);
    return $c;
}

// ---------- rendering ----------

function um_rgb(string $hex): string {
    return implode(',', array_map('hexdec', str_split(substr($hex, 1), 2)));
}

/** Splits a login page into [its leading PHP block, the HTML after it], or null if it isn't laid out that way. */
function um_split(string $php): ?array {
    if (!preg_match('/\A<\?php\b(.*?)\n\?>[ \t]*\r?\n/is', $php, $m)) return null;
    return [$m[1], substr($php, strlen($m[0]))];
}

/** The theme's HTML with the settings filled in, each escaped for where it lands. */
function um_theme_html(array $c): ?string {
    $src = @file_get_contents(um_plugin_dir() . "/themes/{$c['THEME']}_login.php");
    if ($src === false || !($parts = um_split($src))) return null;
    $name = $c['SERVER_NAME'] !== '' ? $c['SERVER_NAME'] : um_server_name();
    // The subtitle sits inside a '...' JS string: JSON-escape it (quotes, backslashes, < > & all \u-escaped).
    $js = substr(json_encode($c['SUBTITLE'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE), 1, -1);
    return strtr($parts[1], [
        '%%SERVER_NAME%%'   => htmlspecialchars($name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        '%%SUBTITLE_TEXT%%' => $js,
        '%%ACCENT_COLOR%%'  => $c['ACCENT_COLOR'],
        '%%ACCENT_RGB%%'    => um_rgb($c['ACCENT_COLOR']),
        '%%NEBULA_RGB%%'    => um_rgb($c['NEBULA_COLOR']),
        '%%NEBULA2_RGB%%'   => um_rgb($c['NEBULA2_COLOR']),
        '%%LIGHTNING_RGB%%' => um_rgb($c['LIGHTNING_COLOR']),
        '%%GLOW_COLOR%%'    => $c['GLOW_COLOR'],
        '%%GLOW_RGB%%'      => um_rgb($c['GLOW_COLOR']),
    ]);
}

/** Unraid's stock login logic + the theme's HTML. */
function um_build(string $stock, array $c): ?string {
    $logic = um_split($stock);
    $html = um_theme_html($c);
    if (!$logic || $html === null) return null;
    return "<?php\n" . UM_MARKER . "{$c['THEME']} */\n" . $logic[0]
        . "\n// Older Unraid had 2FA; the themes still check these.\n"
        . "\$twoFactorRequired = \$twoFactorRequired ?? false;\n\$token = \$token ?? '';\n?>\n" . $html;
}

// ---------- the live login page ----------

function um_is_ours(string $s): bool    { return strpos($s, UM_MARKER) !== false; }
function um_is_legacy(string $s): bool  { return !um_is_ours($s) && strpos($s, 'const subtitleText') !== false; }

/** Unraid's stock login page for the version that's running now, or null if it can't be found. */
function um_stock(): ?string {
    $login = @file_get_contents(um_login_file());
    if ($login !== false && !um_is_ours($login) && !um_is_legacy($login)) {
        // The live page is stock: keep a fresh copy (it's in RAM, so it always matches this Unraid version).
        @file_put_contents(um_stock_file(), $login);
        return $login;
    }
    $saved = @file_get_contents(um_stock_file());
    if ($saved !== false && !um_is_ours($saved) && !um_is_legacy($saved)) return $saved;
    // Themed by the old install.sh script: its backup is the stock page.
    $legacy = @file_get_contents(um_legacy_backup());
    if ($legacy !== false && !um_is_ours($legacy) && !um_is_legacy($legacy)) {
        @file_put_contents(um_stock_file(), $legacy);
        return $legacy;
    }
    return null;
}

function um_status(): array {
    $login = @file_get_contents(um_login_file());
    if ($login === false) return ['state' => 'missing'];
    if (um_is_ours($login)) {
        preg_match('/' . preg_quote(UM_MARKER, '/') . '(\w+)/', $login, $m);
        return ['state' => 'themed', 'theme' => $m[1] ?? '?'];
    }
    return ['state' => um_is_legacy($login) ? 'legacy' : 'stock'];
}

function um_write_login(string $content): ?string {
    $tmp = um_login_file() . '.unraid-matrix-tmp';
    if (@file_put_contents($tmp, $content) === false) return "couldn't write $tmp";
    exec('php -l ' . escapeshellarg($tmp) . ' 2>&1', $out, $rc);
    if ($rc !== 0) { @unlink($tmp); return 'the result failed a PHP syntax check (' . trim(implode(' ', $out)) . ')'; }
    @chmod($tmp, 0644);
    if (!@rename($tmp, um_login_file())) { @unlink($tmp); return "couldn't replace the login page"; }
    return null;
}

function um_restore(): array {
    $login = @file_get_contents(um_login_file());
    if ($login !== false && !um_is_ours($login) && !um_is_legacy($login)) return [true, 'Stock Unraid login page is in place.'];
    $stock = um_stock();
    if ($stock === null) return [false, "Couldn't find a copy of the stock login page. A reboot brings it back."];
    if ($err = um_write_login($stock)) return [false, "Couldn't restore the stock login page: $err"];
    return [true, 'Restored the stock Unraid login page.'];
}

function um_apply(array $c): array {
    if ($c['ENABLED'] !== 'yes') return um_restore();
    $stock = um_stock();
    if ($stock === null) return [false, "Couldn't find Unraid's stock login page, so the login page was left alone."];
    $page = um_build($stock, $c);
    if ($page === null) return [false, "This Unraid version's login page isn't laid out as expected, so it was left alone."];
    if ($err = um_write_login($page)) return [false, "Left the login page alone: $err"];
    return [true, 'Applied the ' . UM_THEMES[$c['THEME']] . ' theme.'];
}

function um_remember(array $result): void {
    @file_put_contents(um_last_file(), ($result[0] ? 'ok' : 'error') . '|' . date('Y-m-d H:i') . '|' . $result[1]);
}

function um_last(): ?array {
    $s = @file_get_contents(um_last_file());
    return $s ? array_combine(['state', 'when', 'msg'], array_pad(explode('|', $s, 3), 3, '')) : null;
}
