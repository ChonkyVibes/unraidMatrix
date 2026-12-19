<?php
// Included in login.php

$server_name = strtok($_SERVER['HTTP_HOST'],":");
if (!empty($_COOKIE['unraid_'.md5($server_name)])) {
    if (session_status()==PHP_SESSION_NONE) session_start();
    if ($_SESSION && !empty($_SESSION['unraid_user'])) {
        header("Location: /".$start_page);
        exit;
    }
}

function readFromFile($file): string {
    $text = "";
    if (file_exists($file) && filesize($file) > 0) {
        $fp = fopen($file,"r");
        if (flock($fp, LOCK_EX)) {
            $text = fread($fp, filesize($file));
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }
    return $text;
}
function appendToFile($file, $text): void {
    $fp = fopen($file,"a");
    if (flock($fp, LOCK_EX)) { fwrite($fp, $text); fflush($fp); flock($fp, LOCK_UN); fclose($fp); }
}
function writeToFile($file, $text): void {
    $fp = fopen($file,"w");
    if (flock($fp, LOCK_EX)) { fwrite($fp, $text); fflush($fp); flock($fp, LOCK_UN); fclose($fp); }
}
function isValidTimeStamp($timestamp) {
    return ((string) (int) $timestamp === $timestamp) && ($timestamp <= PHP_INT_MAX) && ($timestamp >= ~PHP_INT_MAX);
}
function cleanupFails(string $failFile, int $time): int {
    global $cooldown;
    @mkdir(dirname($failFile), 0755);
    $failText = readFromFile($failFile);
    $fails = explode("\n", trim($failText));
    $updateFails = false;
    foreach ((array) $fails as $key => $value) {
        if (!isValidTimeStamp($value) || ($time - $value > $cooldown) || ($value > $time)) { unset($fails[$key]); $updateFails = true; }
    }
    if ($updateFails) { writeToFile($failFile, implode("\n", $fails)."\n"); }
    return count($fails);
}
function verifyUsernamePassword(string $username, string $password): bool {
    if ($username != "root") return false;
    $output = exec("/usr/bin/getent shadow $username");
    if ($output === false) return false;
    $credentials = explode(":", $output);
    return password_verify($password, $credentials[1]);
}
function verifyTwoFactorToken(string $username, string $token): bool {
    try {
        $curlClient = curl_init();
        curl_setopt($curlClient, CURLOPT_HEADER, true);
        curl_setopt($curlClient, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curlClient, CURLOPT_UNIX_SOCKET_PATH, '/var/run/unraid-api.sock');
        curl_setopt($curlClient, CURLOPT_URL, 'http://unixsocket/verify');
        curl_setopt($curlClient, CURLOPT_BUFFERSIZE, 256);
        curl_setopt($curlClient, CURLOPT_TIMEOUT, 5);
        curl_setopt($curlClient, CURLOPT_HTTPHEADER, array('Content-Type:application/json', 'Origin: /var/run/unraid-notifications.sock'));
        curl_setopt($curlClient, CURLOPT_POSTFIELDS, json_encode(['username' => $username, 'token' => $token]));
        curl_exec($curlClient);
        $httpCode = curl_getinfo($curlClient, CURLINFO_HTTP_CODE);
        curl_close($curlClient);
        if ($httpCode !== 200 && $httpCode !== 204) { exec("logger -t webGUI ".escapeshellarg("2FA code for {$username} is invalid, blocking access!")); return false; }
        exec("logger -t webGUI ".escapeshellarg("2FA code for {$username} is valid, allowing login!"));
        return true;
    } catch (Exception $exception) { return false; }
}
function endsWith($haystack, $needle): bool { return substr_compare($haystack, $needle, -strlen($needle)) === 0; }
function isWildcardCert(): bool { global $server_name; return endsWith($server_name, '.myunraid.net'); }
function isLocalAccess(): bool { global $nginx, $server_name; return isWildcardCert() && $nginx['NGINX_LANFQDN'] === $server_name; }
function isRemoteAccess(): bool { global $nginx, $server_name; return isWildcardCert() && $nginx['NGINX_WANFQDN'] === $server_name; }
function isLocalTwoFactorEnabled(): bool { global $nginx, $my_servers; return $nginx['NGINX_USESSL'] === "auto" && ($my_servers['local']['2Fa']??'') === 'yes'; }
function isRemoteTwoFactorEnabled(): bool { global $my_servers; return ($my_servers['remote']['2Fa']??'') === 'yes'; }

$my_servers = @parse_ini_file('/boot/config/plugins/dynamix.my.servers/myservers.cfg', true);
$nginx = @parse_ini_file('/var/local/emhttp/nginx.ini');
$maxFails = 3; $cooldown = 15 * 60;
$remote_addr = $_SERVER['REMOTE_ADDR'] ?? "unknown";
$failFile = "/var/log/pwfail/{$remote_addr}";
$username = $_POST['username']??''; $password = $_POST['password']??''; $token = $_REQUEST['token']??'';
$twoFactorRequired = (isLocalAccess() && isLocalTwoFactorEnabled()) || (isRemoteAccess() && isRemoteTwoFactorEnabled());

if (!empty($username) && !empty($password)) {
    try {
        if (isWildcardCert() && $twoFactorRequired && empty($token)) throw new Exception(_('No 2FA token detected'));
        $time = time(); $failCount = cleanupFails($failFile, $time);
        if ($failCount >= $maxFails) { if ($failCount == $maxFails) exec("logger -t webGUI ".escapeshellarg("Ignoring login attempts for {$username} from {$remote_addr}")); throw new Exception(_('Too many invalid login attempts')); }
        if (!verifyUsernamePassword($username, $password)) throw new Exception(_('Invalid username or password'));
        if (isWildcardCert() && $twoFactorRequired && !verifyTwoFactorToken($username, $token)) throw new Exception(_('Invalid 2FA token'));
        @unlink($failFile);
        if (session_status()==PHP_SESSION_NONE) session_start();
        $_SESSION['unraid_login'] = time(); $_SESSION['unraid_user'] = $username;
        session_regenerate_id(true); session_write_close();
        exec("logger -t webGUI ".escapeshellarg("Successful login user {$username} from {$remote_addr}"));
        header("Location: /".$start_page); exit;
    } catch (Exception $exception) {
        $error = $exception->getMessage();
        exec("logger -t webGUI ".escapeshellarg("Unsuccessful login user {$username} from {$remote_addr}"));
        appendToFile($failFile, $time."\n");
    }
}

$boot = "/boot/config/plugins/dynamix"; $myFile = "case-model.cfg";
$myCase = file_exists("$boot/$myFile") ? file_get_contents("$boot/$myFile") : false;
extract(parse_plugin_cfg('dynamix', true));
$theme_dark = in_array($display['theme'], ['black', 'gray']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="content-type" content="text/html; charset=UTF-8">
    <meta http-equiv="Cache-Control" content="no-cache">
    <meta http-equiv="Pragma" content="no-cache">
    <meta http-equiv="Expires" content="0">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta http-equiv="Content-Security-Policy" content="block-all-mixed-content">
    <meta name="referrer" content="same-origin">
    <title>%%SERVER_NAME%%/Login</title>
    <style>
    @font-face{font-family:clear-sans;font-weight:normal;font-style:normal;src:url('/webGui/styles/clear-sans.woff?v=20220513') format('woff')}
    @font-face{font-family:clear-sans;font-weight:bold;font-style:normal;src:url('/webGui/styles/clear-sans-bold.woff?v=20220513') format('woff')}

    *, *::before, *::after { box-sizing: border-box; }

    body {
        background: #0a0010;
        color: %%ACCENT_COLOR%%;
        font-family: 'clear-sans', 'Segoe UI', sans-serif;
        margin: 0; padding: 0;
        display: flex;
        justify-content: center;
        align-items: center;
        height: 100vh;
        overflow: hidden;
    }

    #bg-canvas {
        position: fixed;
        inset: 0; width: 100%; height: 100%;
        pointer-events: none;
        z-index: 0;
    }

    /* ── Scanline overlay ── */
    .scanlines {
        position: fixed;
        inset: 0;
        background: repeating-linear-gradient(
            to bottom,
            transparent 0px, transparent 3px,
            rgba(0,0,0,0.08) 3px, rgba(0,0,0,0.08) 4px
        );
        pointer-events: none;
        z-index: 2;
    }

    .vignette {
        position: fixed;
        inset: 0;
        background: radial-gradient(ellipse at center, transparent 40%, rgba(5,0,15,0.85) 100%);
        pointer-events: none;
        z-index: 3;
    }

    /* ── Login panel ── */
    #login {
        position: relative;
        z-index: 10;
        width: 420px;
        background: rgba(10, 0, 22, 0.9);
        border-radius: 4px;
        overflow: visible;
    }

    /* Clipped corner chrome effect */
    #login::before {
        content: '';
        position: absolute;
        inset: -1px;
        background: linear-gradient(135deg,
            %%ACCENT_COLOR%% 0px, %%ACCENT_COLOR%% 20px,
            transparent 20px, transparent calc(100% - 20px),
            %%ACCENT_COLOR%% calc(100% - 20px), %%ACCENT_COLOR%% 100%
        );
        border-radius: 4px;
        z-index: -1;
        opacity: 0.5;
    }

    #login::after {
        content: '';
        position: absolute;
        inset: 0;
        border: 1px solid rgba(%%ACCENT_RGB%%, 0.2);
        border-radius: 4px;
        pointer-events: none;
    }

    /* ── Corner brackets ── */
    .corner { position: absolute; width: 16px; height: 16px; }
    .corner-tl { top: -1px; left: -1px; border-top: 2px solid %%ACCENT_COLOR%%; border-left: 2px solid %%ACCENT_COLOR%%; }
    .corner-tr { top: -1px; right: -1px; border-top: 2px solid %%ACCENT_COLOR%%; border-right: 2px solid %%ACCENT_COLOR%%; }
    .corner-bl { bottom: -1px; left: -1px; border-bottom: 2px solid %%ACCENT_COLOR%%; border-left: 2px solid %%ACCENT_COLOR%%; }
    .corner-br { bottom: -1px; right: -1px; border-bottom: 2px solid %%ACCENT_COLOR%%; border-right: 2px solid %%ACCENT_COLOR%%; }

    /* ── Header ── */
    .panel-head {
        padding: 1.6rem 2rem 1.3rem;
        border-bottom: 1px solid rgba(%%ACCENT_RGB%%, 0.12);
        position: relative;
        text-align: center;
    }

    /* Glitch name */
    h1 {
        font-size: 1.7rem;
        font-weight: bold;
        color: #fff;
        margin: 0 0 0.1rem;
        letter-spacing: 0.12em;
        text-transform: uppercase;
        position: relative;
        display: inline-block;
    }

    h1::before, h1::after {
        content: attr(data-text);
        position: absolute;
        top: 0; left: 0;
        width: 100%; height: 100%;
    }

    h1::before {
        color: %%ACCENT_COLOR%%;
        animation: glitch1 4s infinite;
        clip-path: polygon(0 30%, 100% 30%, 100% 50%, 0 50%);
    }

    h1::after {
        color: %%GLOW_COLOR%%;
        animation: glitch2 4s infinite;
        clip-path: polygon(0 60%, 100% 60%, 100% 75%, 0 75%);
    }

    @keyframes glitch1 {
        0%, 90%, 100% { transform: translate(0); opacity: 0; }
        92%            { transform: translate(-3px, 1px); opacity: 0.8; }
        94%            { transform: translate(3px, -1px); opacity: 0.8; }
        96%            { transform: translate(0); opacity: 0; }
    }

    @keyframes glitch2 {
        0%, 91%, 100% { transform: translate(0); opacity: 0; }
        93%            { transform: translate(3px, 1px); opacity: 0.7; }
        95%            { transform: translate(-3px, -1px); opacity: 0.7; }
        97%            { transform: translate(0); opacity: 0; }
    }

    .system-id {
        font-size: 0.58rem;
        color: rgba(%%ACCENT_RGB%%, 0.35);
        letter-spacing: 0.35em;
        text-transform: uppercase;
        margin-bottom: 0;
    }

    /* ── Hex grid decoration ── */
    .hex-row {
        display: flex;
        justify-content: center;
        gap: 6px;
        margin: 0.9rem 0 0;
    }

    .hex {
        width: 10px; height: 10px;
        background: rgba(%%ACCENT_RGB%%, 0.08);
        border: 1px solid rgba(%%ACCENT_RGB%%, 0.25);
        clip-path: polygon(50% 0%, 100% 25%, 100% 75%, 50% 100%, 0% 75%, 0% 25%);
        animation: hexPulse 3s ease-in-out infinite;
    }

    .hex:nth-child(2) { animation-delay: 0.4s; }
    .hex:nth-child(3) { animation-delay: 0.8s; background: rgba(%%ACCENT_RGB%%, 0.25); }
    .hex:nth-child(4) { animation-delay: 1.2s; }
    .hex:nth-child(5) { animation-delay: 1.6s; }

    @keyframes hexPulse {
        0%, 100% { background: rgba(%%ACCENT_RGB%%, 0.08); }
        50%       { background: rgba(%%ACCENT_RGB%%, 0.3); box-shadow: 0 0 6px rgba(%%ACCENT_RGB%%, 0.4); }
    }

    /* ── Subtitle typewriter ── */
    .subtitle {
        font-size: 0.62rem;
        color: rgba(%%ACCENT_RGB%%, 0.45);
        letter-spacing: 0.25em;
        text-transform: uppercase;
        min-height: 1em;
        margin-top: 0.5rem;
    }

    .subtitle-cursor {
        display: inline-block;
        width: 6px; height: 0.7em;
        background: %%ACCENT_COLOR%%;
        margin-left: 1px;
        vertical-align: middle;
        animation: blink 1s step-end infinite;
    }

    @keyframes blink { 0%, 100% { opacity: 1; } 50% { opacity: 0; } }

    /* ── Form body ── */
    .panel-body { padding: 1.5rem 2rem 1.6rem; }

    .field-label {
        font-size: 0.58rem;
        letter-spacing: 0.22em;
        color: rgba(%%ACCENT_RGB%%, 0.4);
        text-transform: uppercase;
        margin-bottom: 0.28rem;
        display: flex;
        align-items: center;
        gap: 0.4rem;
    }

    .field-label::before {
        content: '';
        display: inline-block;
        width: 4px; height: 4px;
        background: %%ACCENT_COLOR%%;
        clip-path: polygon(50% 0%, 100% 25%, 100% 75%, 50% 100%, 0% 75%, 0% 25%);
    }

    .input-row {
        display: flex;
        align-items: center;
        background: rgba(%%ACCENT_RGB%%, 0.03);
        border: 1px solid rgba(%%ACCENT_RGB%%, 0.18);
        border-left: 3px solid rgba(%%ACCENT_RGB%%, 0.5);
        border-radius: 2px;
        padding: 0 0.85rem;
        margin-bottom: 1.1rem;
        transition: border-color 0.2s, box-shadow 0.2s, background 0.2s;
    }

    .input-row:focus-within {
        border-color: rgba(%%ACCENT_RGB%%, 0.7);
        border-left-color: %%ACCENT_COLOR%%;
        background: rgba(%%ACCENT_RGB%%, 0.06);
        box-shadow: 0 0 0 2px rgba(%%ACCENT_RGB%%, 0.08), 4px 0 12px rgba(%%ACCENT_RGB%%, 0.1);
    }

    .input-prefix {
        color: rgba(%%ACCENT_RGB%%, 0.5);
        font-size: 0.75rem;
        font-family: monospace;
        padding-right: 0.5rem;
        flex-shrink: 0;
        user-select: none;
        letter-spacing: 0;
    }

    .input-row input {
        flex: 1;
        background: transparent;
        border: none; outline: none;
        color: #e0d0ff;
        font-family: 'clear-sans', monospace;
        font-size: 0.88rem;
        padding: 0.65rem 0;
        caret-color: %%ACCENT_COLOR%%;
        letter-spacing: 0.04em;
    }

    .input-row input::placeholder { color: rgba(%%ACCENT_RGB%%, 0.18); letter-spacing: 0.04em; }

    /* ── Submit ── */
    .btn-wrap { width: 100%; margin-top: 0.3rem; }

    .button, .button--small {
        width: 100%;
        background: rgba(%%ACCENT_RGB%%, 0.07);
        color: %%ACCENT_COLOR%%;
        border: 1px solid rgba(%%ACCENT_RGB%%, 0.4);
        border-left: 3px solid %%ACCENT_COLOR%%;
        border-radius: 2px;
        padding: 0.72rem 1rem;
        font-size: 0.72rem;
        font-family: 'clear-sans', monospace;
        font-weight: bold;
        letter-spacing: 0.3em;
        text-transform: uppercase;
        text-align: center;
        text-decoration: none;
        display: block;
        cursor: pointer;
        transition: all 0.2s;
        position: relative;
        overflow: hidden;
    }

    .button::before, .button--small::before {
        content: '';
        position: absolute;
        top: 0; left: -100%;
        width: 60%; height: 100%;
        background: linear-gradient(90deg, transparent, rgba(%%ACCENT_RGB%%, 0.12), transparent);
        transition: left 0.4s ease;
    }

    .button:hover::before, .button--small:hover::before { left: 150%; }

    .button:hover, .button--small:hover {
        background: rgba(%%ACCENT_RGB%%, 0.15);
        border-color: %%ACCENT_COLOR%%;
        box-shadow: 0 0 20px rgba(%%ACCENT_RGB%%, 0.2), inset 0 0 20px rgba(%%ACCENT_RGB%%, 0.05);
        color: #fff;
    }

    /* ── Error ── */
    .error {
        color: #ff6b9d;
        font-size: 0.75rem;
        margin-bottom: 0.8rem;
        padding: 0.5rem 0.75rem;
        background: rgba(255,60,100,0.06);
        border: 1px solid rgba(255,60,100,0.2);
        border-left: 3px solid #ff6b9d;
        border-radius: 2px;
        letter-spacing: 0.03em;
    }

    /* ── Status bar ── */
    .status-bar {
        display: flex;
        align-items: center;
        gap: 0.6rem;
        margin-top: 1.2rem;
        padding-top: 0.85rem;
        border-top: 1px solid rgba(%%ACCENT_RGB%%, 0.08);
        font-size: 0.56rem;
        color: rgba(%%ACCENT_RGB%%, 0.22);
        letter-spacing: 0.14em;
        text-transform: uppercase;
    }

    .status-bar-right {
        margin-left: auto;
        font-size: 0.52rem;
        font-family: monospace;
        color: rgba(%%ACCENT_RGB%%, 0.18);
        letter-spacing: 0.05em;
    }

    .status-dot {
        width: 5px; height: 5px;
        clip-path: polygon(50% 0%, 100% 25%, 100% 75%, 50% 100%, 0% 75%, 0% 25%);
        background: %%ACCENT_COLOR%%;
        flex-shrink: 0;
        animation: dotPulse 2s ease-in-out infinite;
    }

    @keyframes dotPulse {
        0%, 100% { opacity: 1; }
        50%       { opacity: 0.2; }
    }

    .recovery {
        display: block; text-align: center;
        margin-top: 0.85rem;
        font-size: 0.62rem;
        color: rgba(%%ACCENT_RGB%%, 0.22);
        text-decoration: none; letter-spacing: 0.06em;
        transition: color 0.2s;
    }
    .recovery:hover { color: rgba(%%ACCENT_RGB%%, 0.6); }

    .hidden { display: none; }

    [class^="case-"], [class*=" case-"] {
        font-family: 'cases' !important; speak: none;
        font-style: normal; font-weight: normal; font-variant: normal;
        text-transform: none; line-height: 1;
        -webkit-font-smoothing: antialiased; -moz-osx-font-smoothing: grayscale;
    }

    @media (max-width: 500px) {
        #login { width: 93%; }
        .panel-head, .panel-body { padding-left: 1.3rem; padding-right: 1.3rem; }
        h1 { font-size: 1.3rem; }
    }
    </style>
    <link type="text/css" rel="stylesheet" href="<?autov("/webGui/styles/default-cases.css")?>">
    <link type="image/png" rel="shortcut icon" href="/webGui/images/<?=$var['mdColor']?>.png">
</head>

<body>
    <canvas id="bg-canvas"></canvas>
    <div class="scanlines"></div>
    <div class="vignette"></div>

    <section id="login">
        <div class="corner corner-tl"></div>
        <div class="corner corner-tr"></div>
        <div class="corner corner-bl"></div>
        <div class="corner corner-br"></div>

        <div class="panel-head">
            <h1 data-text="%%SERVER_NAME%%">%%SERVER_NAME%%</h1>
            <div class="system-id">sys-id: <span id="sysid">--------</span></div>
            <div class="hex-row">
                <div class="hex"></div><div class="hex"></div><div class="hex"></div>
                <div class="hex"></div><div class="hex"></div>
            </div>
            <div class="subtitle" id="subtitle"><span class="subtitle-cursor"></span></div>
        </div>

        <div class="panel-body">
            <form class="js-removeTimeout" action="/login" method="POST">
                <? if (($twoFactorRequired && !empty($token)) || !$twoFactorRequired) { ?>

                    <? if ($error) echo "<div class='error'>$error</div>"; ?>

                    <div class="field-label">Identifier</div>
                    <div class="input-row">
                        <span class="input-prefix">ID://</span>
                        <input name="username" type="text" placeholder="<?=_('Username')?>" autocapitalize="none" autocomplete="off" spellcheck="false" autofocus required>
                    </div>

                    <div class="field-label">Auth key</div>
                    <div class="input-row">
                        <span class="input-prefix">KY://</span>
                        <input name="password" type="password" placeholder="<?=_('Password')?>" required>
                    </div>

                    <? if ($twoFactorRequired && !empty($token)) { ?>
                        <input name="token" type="hidden" value="<?= htmlspecialchars((string)$token, ENT_QUOTES, 'UTF-8') ?>">
                    <? } ?>

                    <div class="btn-wrap">
                        <button type="submit" class="button button--small"><?=_('Authenticate')?></button>
                    </div>

                <? } else { ?>
                    <? if ($error) { ?>
                        <div class="error"><?= $error ?></div>
                    <? } else { ?>
                        <div class="error" title="<?= _('Please access this server via the My Servers Dashboard') ?>"><?= _('No 2FA token detected') ?></div>
                    <? } ?>
                    <a href="https://forums.unraid.net/my-servers/" class="button button--small"><?=_('Go to My Servers Dashboard')?></a>
                <? } ?>

                <script type="text/javascript">
                    document.cookie = "cookietest=1";
                    cookieEnabled = document.cookie.indexOf("cookietest=") != -1;
                    document.cookie = "cookietest=1; expires=Thu, 01-Jan-1970 00:00:01 GMT";
                    if (!cookieEnabled) {
                        const e = document.createElement('div');
                        e.className = 'error';
                        e.textContent = "<?=_('Please enable cookies to use the Unraid webGUI')?>";
                        document.body.textContent = '';
                        document.body.appendChild(e);
                    }
                </script>
            </form>

            <? if (($twoFactorRequired && !empty($token)) || !$twoFactorRequired) { ?>
                <div class="js-addTimeout hidden">
                    <div class="error" style="margin-top:0.75rem;"><?=_('Transparent 2FA Token timed out')?></div>
                    <a href="https://forums.unraid.net/my-servers/" class="button button--small"><?=_('Go to My Servers Dashboard')?></a>
                </div>
            <? } ?>

            <div class="status-bar">
                <div class="status-dot"></div>
                <span>Uplink secure</span>
                <span class="status-bar-right" id="clock">--:--:--</span>
            </div>

            <? if (($twoFactorRequired && !empty($token)) || !$twoFactorRequired) { ?>
                <a href="https://docs.unraid.net/go/lost-root-password/" target="_blank" class="recovery js-removeTimeout"><?=_('Password recovery')?></a>
            <? } ?>
        </div>
    </section>

    <? if ($twoFactorRequired && !empty($token)) { ?>
        <script type="text/javascript">
            const $elsToRemove = document.querySelectorAll('.js-removeTimeout');
            const $elsToShow   = document.querySelectorAll('.js-addTimeout');
            const tokenName = <?= json_encode((string)$token, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>.slice(-20);
            const ts = Date.now();
            const timeoutStarted = sessionStorage.getItem(tokenName) ? Number(sessionStorage.getItem(tokenName)) : ts;
            const timeoutDiff = ts - timeoutStarted;
            const timeoutMS = 297000 - timeoutDiff;
            sessionStorage.setItem(tokenName, timeoutStarted);
            setTimeout(() => {
                $elsToRemove.forEach(z => z.remove());
                $elsToShow.forEach(z => z.classList.remove('hidden'));
            }, timeoutMS);
        </script>
    <? } ?>

    <script>
    (function () {

        // ── Background: floating hexagon grid ────────────────────────────────
        const canvas = document.getElementById('bg-canvas');
        const ctx    = canvas.getContext('2d');
        let W, H, hexes = [], particles = [];

        const ACCENT = '%%ACCENT_RGB%%';
        const GLOW   = '%%GLOW_RGB%%';

        function hexPath(cx, cy, r) {
            ctx.beginPath();
            for (let i = 0; i < 6; i++) {
                const a = Math.PI / 180 * (60 * i - 30);
                i === 0 ? ctx.moveTo(cx + r * Math.cos(a), cy + r * Math.sin(a))
                        : ctx.lineTo(cx + r * Math.cos(a), cy + r * Math.sin(a));
            }
            ctx.closePath();
        }

        function buildGrid() {
            hexes = [];
            const r = 28, col = Math.cos(Math.PI/6);
            const cols = Math.ceil(W / (r * col * 2)) + 2;
            const rows = Math.ceil(H / (r * 1.5)) + 2;
            for (let row = -1; row < rows; row++) {
                for (let col2 = -1; col2 < cols; col2++) {
                    const x = col2 * r * col * 2 + (row % 2 ? r * col : 0);
                    const y = row * r * 1.5;
                    hexes.push({
                        x, y, r,
                        phase: Math.random() * Math.PI * 2,
                        speed: 0.003 + Math.random() * 0.005,
                        bright: Math.random() > 0.92,
                    });
                }
            }
        }

        function buildParticles() {
            particles = [];
            for (let i = 0; i < 40; i++) {
                particles.push({
                    x: Math.random() * W,
                    y: Math.random() * H,
                    vx: (Math.random() - 0.5) * 0.4,
                    vy: -0.3 - Math.random() * 0.5,
                    alpha: Math.random() * 0.5 + 0.1,
                    r: Math.random() * 1.5 + 0.5,
                    life: Math.random(),
                });
            }
        }

        function resize() {
            W = canvas.width  = window.innerWidth;
            H = canvas.height = window.innerHeight;
            buildGrid();
            buildParticles();
        }

        function draw(ts) {
            ctx.clearRect(0, 0, W, H);

            // deep background
            ctx.fillStyle = '#0a0010';
            ctx.fillRect(0, 0, W, H);

            // hex grid
            const t = ts * 0.001;
            for (const h of hexes) {
                const pulse = 0.5 + 0.5 * Math.sin(t * h.speed * 6 + h.phase);
                const a = h.bright
                    ? 0.12 + pulse * 0.25
                    : 0.03 + pulse * 0.06;
                hexPath(h.x, h.y, h.r - 1);
                ctx.strokeStyle = `rgba(${ACCENT}, ${a})`;
                ctx.lineWidth   = h.bright ? 0.8 : 0.4;
                ctx.stroke();
                if (h.bright && pulse > 0.85) {
                    ctx.fillStyle = `rgba(${ACCENT}, ${(pulse - 0.85) * 0.3})`;
                    ctx.fill();
                }
            }

            // data stream particles
            for (const p of particles) {
                ctx.beginPath();
                ctx.arc(p.x, p.y, p.r, 0, Math.PI * 2);
                ctx.fillStyle = `rgba(${Math.random() > 0.3 ? ACCENT : GLOW}, ${p.alpha * p.life})`;
                ctx.fill();
                p.x += p.vx; p.y += p.vy;
                p.life -= 0.004;
                if (p.life <= 0 || p.y < -10) {
                    p.x = Math.random() * W;
                    p.y = H + 5;
                    p.life = Math.random() * 0.6 + 0.4;
                    p.vx = (Math.random() - 0.5) * 0.4;
                    p.vy = -0.3 - Math.random() * 0.5;
                }
            }

            // occasional horizontal data scan line
            const scanY = (t * 60) % (H + 40) - 20;
            const scanGrad = ctx.createLinearGradient(0, scanY - 1, 0, scanY + 1);
            scanGrad.addColorStop(0,   `rgba(${ACCENT}, 0)`);
            scanGrad.addColorStop(0.5, `rgba(${ACCENT}, 0.06)`);
            scanGrad.addColorStop(1,   `rgba(${ACCENT}, 0)`);
            ctx.fillStyle = scanGrad;
            ctx.fillRect(0, scanY - 1, W, 3);

            requestAnimationFrame(draw);
        }

        resize();
        requestAnimationFrame(draw);
        window.addEventListener('resize', resize);

        // ── Live clock ───────────────────────────────────────────────────────
        function tick() {
            const n = new Date();
            document.getElementById('clock').textContent =
                String(n.getHours()).padStart(2,'0') + ':' +
                String(n.getMinutes()).padStart(2,'0') + ':' +
                String(n.getSeconds()).padStart(2,'0');
        }
        tick();
        setInterval(tick, 1000);

        // ── Random system ID ─────────────────────────────────────────────────
        const chars = '0123456789ABCDEF';
        let sysId = Array.from({length: 8}, () => chars[Math.floor(Math.random() * chars.length)]).join('');
        document.getElementById('sysid').textContent = sysId;

        // Occasional single-char glitch on the ID
        setInterval(() => {
            if (Math.random() > 0.6) {
                const idx = Math.floor(Math.random() * sysId.length);
                const glitched = sysId.slice(0, idx) + chars[Math.floor(Math.random() * chars.length)] + sysId.slice(idx + 1);
                document.getElementById('sysid').textContent = glitched;
                setTimeout(() => document.getElementById('sysid').textContent = sysId, 80);
            }
        }, 600);

        // ── Typewriter subtitle ──────────────────────────────────────────────
        const subtitleEl   = document.getElementById('subtitle');
        const subtitleText = '%%SUBTITLE_TEXT%%';
        let charIndex = 0;
        function typeWriter() {
            if (charIndex < subtitleText.length) {
                const cursor = subtitleEl.querySelector('.subtitle-cursor');
                subtitleEl.insertBefore(document.createTextNode(subtitleText[charIndex]), cursor);
                charIndex++;
                setTimeout(typeWriter, 65 + Math.random() * 45);
            }
        }
        setTimeout(typeWriter, 500);

    })();
    </script>
</body>
</html>
