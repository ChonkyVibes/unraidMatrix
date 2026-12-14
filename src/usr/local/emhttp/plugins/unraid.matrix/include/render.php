<?php
/* Matrix Login for Unraid: shared by the settings page, the preview, uploads and the apply script.
 *
 * How a theme is installed: Unraid's own login logic (the PHP block at the top of the
 * stock .login.php: sessions, password checks, lockouts) is kept exactly as this Unraid
 * version ships it, and only the HTML below it is swapped for the theme's. So login
 * security fixes in Unraid updates keep working with a theme on.
 */

const UM_NAME   = 'unraid.matrix';
const UM_THEMES = [
    'matrix'    => 'Matrix rain',
    'space'     => 'Deep space',
    'storm'     => 'Thunderstorm',
    'cyber'     => 'Cyberpunk',
    'amber'     => 'Amber CRT',
    'synthwave' => 'Synthwave',
    'minimal'   => 'Minimal',
];
const UM_RANDOM = ['random-boot' => 'Random (new theme each boot)', 'random-load' => 'Random (new theme each visit)'];
const UM_COLORS = ['ACCENT_COLOR', 'NEBULA_COLOR', 'NEBULA2_COLOR', 'LIGHTNING_COLOR', 'GLOW_COLOR', 'GRID_COLOR'];
// Each theme's own colours: what "Reset colours" puts back, and what random mode uses.
const UM_PALETTES = [
    'matrix'    => ['ACCENT_COLOR' => '#00ff41'],
    'space'     => ['ACCENT_COLOR' => '#a78bfa', 'NEBULA_COLOR' => '#7b2fff', 'NEBULA2_COLOR' => '#ff2f7b'],
    'storm'     => ['ACCENT_COLOR' => '#7ab8d4', 'LIGHTNING_COLOR' => '#c8e8ff'],
    'cyber'     => ['ACCENT_COLOR' => '#c724ff', 'GLOW_COLOR' => '#ff00aa'],
    'amber'     => ['ACCENT_COLOR' => '#ffb000'],
    'synthwave' => ['ACCENT_COLOR' => '#ff3cac', 'GRID_COLOR' => '#29d3ff'],
    'minimal'   => ['ACCENT_COLOR' => '#6ea8fe'],
];
// Which extra colours each theme uses (the accent is used by all of them).
const UM_THEME_COLORS = [
    'space' => ['NEBULA_COLOR', 'NEBULA2_COLOR'], 'storm' => ['LIGHTNING_COLOR'],
    'cyber' => ['GLOW_COLOR'], 'synthwave' => ['GRID_COLOR'],
];
const UM_IMAGES = ['logo' => 512 * 1024, 'background' => 3 * 1024 * 1024];  // max upload size
const UM_IMAGE_TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/gif' => 'gif'];
const UM_MARKER = '/* unraid.matrix theme=';

// UM_ROOT lets the test suite run all of this against a fake filesystem.
function um_path(string $p): string { return (getenv('UM_ROOT') ?: '') . $p; }
function um_plugin_dir(): string   { return um_path('/usr/local/emhttp/plugins/' . UM_NAME); }
function um_cfg_dir(): string      { return um_path('/boot/config/plugins/' . UM_NAME); }
function um_cfg_file(): string     { return um_cfg_dir() . '/' . UM_NAME . '.cfg'; }
function um_login_file(): string   { return um_path('/usr/local/emhttp/webGui/include/.login.php'); }
function um_stock_file(): string   { return um_path('/usr/local/emhttp/webGui/include/.login.unraid-matrix-stock.php'); }
function um_legacy_backup(): string { return um_path('/usr/local/emhttp/webGui/include/.login_backup.php'); } // old install.sh
function um_rendered_dir(): string { return um_plugin_dir() . '/rendered'; }  // RAM: rebuilt at each apply
function um_last_file(): string    { return um_plugin_dir() . '/.last'; }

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
    if (!isset(UM_THEMES[$c['THEME'] ?? '']) && !isset(UM_RANDOM[$c['THEME'] ?? ''])) $c['THEME'] = 'matrix';
    foreach (UM_COLORS as $k) {
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $c[$k] ?? '')) $c[$k] = $d[$k] ?? '#00ff41';
        $c[$k] = strtolower($c[$k]);
    }
    $c['SERVER_NAME'] = um_clean_text($c['SERVER_NAME'] ?? '', 40);
    $c['SUBTITLE']    = um_clean_text($c['SUBTITLE'] ?? '', 80);
    $c['BANNER']      = um_clean_text($c['BANNER'] ?? '', 140);
    $c['MOTION']      = in_array($c['MOTION'] ?? '', ['auto', 'full', 'reduced'], true) ? $c['MOTION'] : 'auto';
    $c['BG_OPACITY']  = max(5, min(100, (int)($c['BG_OPACITY'] ?? 35)));
    return $c;
}

function um_is_random(array $c): bool { return isset(UM_RANDOM[$c['THEME']]); }
function um_theme_label(string $t): string { return UM_THEMES[$t] ?? UM_RANDOM[$t] ?? $t; }

// ---------- images (logo, background) ----------

function um_image_file(string $kind): ?string {
    foreach (UM_IMAGE_TYPES as $ext) {
        $f = um_cfg_dir() . "/$kind.$ext";
        if (is_file($f)) return $f;
    }
    return null;
}

/** data: URI for a stored image, so the login page (which visitors see before logging in) needs no extra request. */
function um_image_data(string $kind): ?string {
    $f = um_image_file($kind);
    if (!$f) return null;
    $mime = array_search(pathinfo($f, PATHINFO_EXTENSION), UM_IMAGE_TYPES, true);
    $data = @file_get_contents($f);
    return ($mime && $data !== false) ? "data:$mime;base64," . base64_encode($data) : null;
}

/** Stores an uploaded image after checking it really is one. Returns an error message or null. */
function um_store_image(string $kind, string $tmp, int $size): ?string {
    if (!isset(UM_IMAGES[$kind])) return 'Unknown image.';
    if ($size > UM_IMAGES[$kind]) return 'Too big: the limit is ' . round(UM_IMAGES[$kind] / 1048576, 1) . ' MB.';
    $info = @getimagesize($tmp);
    $ext = $info ? (UM_IMAGE_TYPES[$info['mime']] ?? null) : null;
    if (!$ext) return 'Use a PNG, JPG, WebP or GIF image.';
    @mkdir(um_cfg_dir(), 0777, true);
    um_remove_image($kind);
    if (!@copy($tmp, um_cfg_dir() . "/$kind.$ext")) return "Couldn't save it to the flash drive.";
    return null;
}

function um_remove_image(string $kind): void {
    foreach (UM_IMAGE_TYPES as $ext) @unlink(um_cfg_dir() . "/$kind.$ext");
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

function um_js(string $s): string {
    // For text inside a '...' JS string: quotes, backslashes, < > & all \u-escaped.
    return substr(json_encode($s, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE), 1, -1);
}

function um_html(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8'); }

/** Inserts $add after the first match of $pattern (or before it, with $before). Leaves $html alone if there's no match. */
function um_insert(string $html, string $pattern, string $add, bool $before = false): string {
    if (!preg_match($pattern, $html, $m, PREG_OFFSET_CAPTURE)) return $html;
    $at = $before ? $m[0][1] : $m[0][1] + strlen($m[0][0]);
    return substr($html, 0, $at) . $add . substr($html, $at);
}

/** Extras that work on every theme: reduced motion, banner line, logo, background image. */
function um_decorate(string $html, array $c, ?array $images): string {
    $rgb = um_rgb($c['ACCENT_COLOR']);
    $motion = um_js($c['MOTION']);
    $head = <<<HTML

    <style>
    .um-banner{margin:1rem 0 0;padding:.55rem .8rem;border:1px solid rgba($rgb,.3);border-radius:6px;background:rgba($rgb,.07);color:rgba($rgb,.9);font-size:.7rem;line-height:1.45;letter-spacing:.06em;text-align:center;width:100%;box-sizing:border-box}
    .um-logo{display:block;max-width:140px;max-height:80px;margin:0 auto .85rem;object-fit:contain}
    .um-bg{position:fixed;inset:0;z-index:1;pointer-events:none;background-position:center;background-size:cover;background-repeat:no-repeat}
    html.um-reduced *,html.um-reduced *::before,html.um-reduced *::after{animation-play-state:paused!important}
    </style>
    <script>
    (function(){
        var mode = '$motion';
        var reduce = mode === 'reduced' || (mode === 'auto' && window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches);
        if (!reduce) return;
        document.documentElement.classList.add('um-reduced');
        // Calmer and lighter: canvas animations run at ~8fps instead of 60.
        var raf = window.requestAnimationFrame.bind(window), last = 0;
        window.requestAnimationFrame = function (cb) {
            var wait = Math.max(0, 125 - (performance.now() - last));
            return setTimeout(function(){ last = performance.now(); raf(cb); }, wait);
        };
    })();
    </script>
HTML;
    $html = um_insert($html, '/<head[^>]*>/i', $head);
    if ($images['background'] ?? null) {
        $op = $c['BG_OPACITY'] / 100;
        $html = um_insert($html, '/<body[^>]*>/i', "\n    <div class=\"um-bg\" style=\"opacity:$op;background-image:url('{$images['background']}')\"></div>");
    }
    if ($images['logo'] ?? null) {
        $html = um_insert($html, '/<h1\b/i', "<img class=\"um-logo\" src=\"{$images['logo']}\" alt=\"\">\n            ", true);
    }
    if ($c['BANNER'] !== '') {
        $html = um_insert($html, '#</form>#i', "\n                <div class=\"um-banner\">" . um_html($c['BANNER']) . "</div>");
    }
    return $html;
}

/** One theme's HTML with the settings filled in, each escaped for where it lands. */
function um_theme_html(array $c, ?string $theme = null, ?array $images = null): ?string {
    $theme = $theme ?? $c['THEME'];
    if (!isset(UM_THEMES[$theme])) return null;
    $src = @file_get_contents(um_plugin_dir() . "/themes/{$theme}_login.php");
    if ($src === false || !($parts = um_split($src))) return null;
    if (um_is_random($c)) $c = array_merge($c, UM_PALETTES[$theme]);  // random mode: each theme in its own colours
    $images = $images ?? ['logo' => um_image_data('logo'), 'background' => um_image_data('background')];
    $name = $c['SERVER_NAME'] !== '' ? $c['SERVER_NAME'] : um_server_name();
    $html = strtr($parts[1], [
        '%%SERVER_NAME%%'   => um_html($name),
        '%%SUBTITLE_TEXT%%' => um_js($c['SUBTITLE']),
        '%%ACCENT_COLOR%%'  => $c['ACCENT_COLOR'],
        '%%ACCENT_RGB%%'    => um_rgb($c['ACCENT_COLOR']),
        '%%NEBULA_RGB%%'    => um_rgb($c['NEBULA_COLOR']),
        '%%NEBULA2_RGB%%'   => um_rgb($c['NEBULA2_COLOR']),
        '%%LIGHTNING_RGB%%' => um_rgb($c['LIGHTNING_COLOR']),
        '%%GLOW_COLOR%%'    => $c['GLOW_COLOR'],
        '%%GLOW_RGB%%'      => um_rgb($c['GLOW_COLOR']),
        '%%GRID_COLOR%%'    => $c['GRID_COLOR'],
        '%%GRID_RGB%%'      => um_rgb($c['GRID_COLOR']),
    ]);
    return um_decorate($html, $c, $images);
}

function um_pick_theme(): string { return array_rand(UM_THEMES); }

function um_logic_header(array $logic, string $label): string {
    return "<?php\n" . UM_MARKER . "$label */\n" . $logic[0]
        . "\n// Older Unraid had 2FA; the themes still check these.\n"
        . "\$twoFactorRequired = \$twoFactorRequired ?? false;\n\$token = \$token ?? '';\n?>\n";
}

/**
 * Unraid's stock login logic + the theme's HTML. Returns [page, extra files to write first] or null.
 * "Random each visit" renders every theme to its own file and the page includes one per request.
 */
function um_build(string $stock, array $c): ?array {
    $logic = um_split($stock);
    if (!$logic) return null;
    if ($c['THEME'] === 'random-load') {
        $images = ['logo' => um_image_data('logo'), 'background' => um_image_data('background')];
        $files = [];
        foreach (array_keys(UM_THEMES) as $t) {
            $html = um_theme_html($c, $t, $images);
            if ($html === null) return null;
            $files[um_rendered_dir() . "/$t.php"] = $html;
        }
        $list = var_export(array_keys(UM_THEMES), true);
        $dir = var_export(um_rendered_dir(), true);
        $page = um_logic_header($logic, 'random-load')
            . "<?php \$umThemes = $list; include $dir . '/' . \$umThemes[array_rand(\$umThemes)] . '.php'; ?>\n";
        return [$page, $files];
    }
    $theme = $c['THEME'] === 'random-boot' ? um_pick_theme() : $c['THEME'];
    $html = um_theme_html($c, $theme);
    if ($html === null) return null;
    $label = $c['THEME'] === 'random-boot' ? "random-boot:$theme" : $theme;
    return [um_logic_header($logic, $label) . $html, []];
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
        preg_match('/' . preg_quote(UM_MARKER, '/') . '([\w:-]+)/', $login, $m);
        $label = $m[1] ?? '?';
        if ($label === 'random-load') return ['state' => 'themed', 'label' => 'A random theme on each visit is'];
        if (strpos($label, 'random-boot:') === 0) {
            $t = substr($label, 12);
            return ['state' => 'themed', 'label' => 'Random theme: ' . um_theme_label($t) . ' (this boot) is'];
        }
        return ['state' => 'themed', 'label' => um_theme_label($label) . ' theme is'];
    }
    return ['state' => um_is_legacy($login) ? 'legacy' : 'stock'];
}

function um_lint(string $file): ?string {
    exec('php -l ' . escapeshellarg($file) . ' 2>&1', $out, $rc);
    return $rc === 0 ? null : trim(implode(' ', $out));
}

function um_write_login(string $content, array $extra = []): ?string {
    // Extra files (random-each-visit renders) go in place first, each checked.
    if ($extra) {
        @mkdir(um_rendered_dir(), 0755, true);
        foreach (glob(um_rendered_dir() . '/*.php') ?: [] as $old) if (!isset($extra[$old])) @unlink($old);
        foreach ($extra as $file => $body) {
            if (@file_put_contents("$file.tmp", $body) === false) return "couldn't write $file";
            if ($err = um_lint("$file.tmp")) { @unlink("$file.tmp"); return "a theme failed a PHP syntax check ($err)"; }
            @chmod("$file.tmp", 0644);
            @rename("$file.tmp", $file);
        }
    }
    $tmp = um_login_file() . '.unraid-matrix-tmp';
    if (@file_put_contents($tmp, $content) === false) return "couldn't write $tmp";
    if ($err = um_lint($tmp)) { @unlink($tmp); return "the result failed a PHP syntax check ($err)"; }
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
    $built = um_build($stock, $c);
    if ($built === null) return [false, "This Unraid version's login page isn't laid out as expected, so it was left alone."];
    if ($err = um_write_login($built[0], $built[1])) return [false, "Left the login page alone: $err"];
    $status = um_status();
    return [true, 'Applied: ' . ($status['label'] ?? um_theme_label($c['THEME'])) . ' live.'];
}

function um_remember(array $result): void {
    // Keep status in the root-owned plugin directory, never a shared /tmp path.
    $file = um_last_file();
    $tmp = @tempnam(dirname($file), '.last-');
    if ($tmp === false) return;
    try {
        $status = ($result[0] ? 'ok' : 'error') . '|' . date('Y-m-d H:i') . '|' . $result[1];
        if (@file_put_contents($tmp, $status) === strlen($status)) @rename($tmp, $file);
    } finally {
        if (is_file($tmp)) @unlink($tmp);
    }
}

function um_last(): ?array {
    $s = @file_get_contents(um_last_file());
    return $s ? array_combine(['state', 'when', 'msg'], array_pad(explode('|', $s, 3), 3, '')) : null;
}
