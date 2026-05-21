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
    if (flock($fp, LOCK_EX)) {
        fwrite($fp, $text);
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

function writeToFile($file, $text): void {
    $fp = fopen($file,"w");
    if (flock($fp, LOCK_EX)) {
        fwrite($fp, $text);
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

function isValidTimeStamp($timestamp) {
    return ((string) (int) $timestamp === $timestamp)
        && ($timestamp <= PHP_INT_MAX)
        && ($timestamp >= ~PHP_INT_MAX);
}

function cleanupFails(string $failFile, int $time): int {
    global $cooldown;
    @mkdir(dirname($failFile), 0755);
    $failText = readFromFile($failFile);
    $fails = explode("\n", trim($failText));
    $updateFails = false;
    foreach ((array) $fails as $key => $value) {
        if ( !isValidTimeStamp($value) || ($time - $value > $cooldown) || ($value > $time) ) {
            unset($fails[$key]);
            $updateFails = true;
        }
    }
    if ($updateFails) {
        $failText = implode("\n", $fails)."\n";
        writeToFile($failFile, $failText);
    }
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
        if ($httpCode !== 200 && $httpCode !== 204) {
            exec("logger -t webGUI ".escapeshellarg("2FA code for {$username} is invalid, blocking access!"));
            return false;
        }
        exec("logger -t webGUI ".escapeshellarg("2FA code for {$username} is valid, allowing login!"));
        return true;
    } catch (Exception $exception) {
        return false;
    }
}

function endsWith($haystack, $needle): bool {
    return substr_compare($haystack, $needle, -strlen($needle)) === 0;
}
function isWildcardCert(): bool { global $server_name; return endsWith($server_name, '.myunraid.net'); }
function isLocalAccess(): bool { global $nginx, $server_name; return isWildcardCert() && $nginx['NGINX_LANFQDN'] === $server_name; }
function isRemoteAccess(): bool { global $nginx, $server_name; return isWildcardCert() && $nginx['NGINX_WANFQDN'] === $server_name; }
function isLocalTwoFactorEnabled(): bool { global $nginx, $my_servers; return $nginx['NGINX_USESSL'] === "auto" && ($my_servers['local']['2Fa']??'') === 'yes'; }
function isRemoteTwoFactorEnabled(): bool { global $my_servers; return ($my_servers['remote']['2Fa']??'') === 'yes'; }

$my_servers = @parse_ini_file('/boot/config/plugins/dynamix.my.servers/myservers.cfg', true);
$nginx = @parse_ini_file('/var/local/emhttp/nginx.ini');

$maxFails = 3;
$cooldown = 15 * 60;
$remote_addr = $_SERVER['REMOTE_ADDR'] ?? "unknown";
$failFile = "/var/log/pwfail/{$remote_addr}";

$username = $_POST['username']??'';
$password = $_POST['password']??'';
$token = $_REQUEST['token']??'';

$twoFactorRequired = (isLocalAccess() && isLocalTwoFactorEnabled()) || (isRemoteAccess() && isRemoteTwoFactorEnabled());

if (!empty($username) && !empty($password)) {
    try {
        if (isWildcardCert() && $twoFactorRequired && empty($token)) throw new Exception(_('No 2FA token detected'));
        $time = time();
        $failCount = cleanupFails($failFile, $time);
        if ($failCount >= $maxFails) {
            if ($failCount == $maxFails) exec("logger -t webGUI ".escapeshellarg("Ignoring login attempts for {$username} from {$remote_addr}"));
            throw new Exception(_('Too many invalid login attempts'));
        }
        if (!verifyUsernamePassword($username, $password)) throw new Exception(_('Invalid username or password'));
        if (isWildcardCert() && $twoFactorRequired && !verifyTwoFactorToken($username, $token)) throw new Exception(_('Invalid 2FA token'));
        @unlink($failFile);
        if (session_status()==PHP_SESSION_NONE) session_start();
        $_SESSION['unraid_login'] = time();
        $_SESSION['unraid_user'] = $username;
        session_regenerate_id(true);
        session_write_close();
        exec("logger -t webGUI ".escapeshellarg("Successful login user {$username} from {$remote_addr}"));
        header("Location: /".$start_page);
        exit;
    } catch (Exception $exception) {
        $error = $exception->getMessage();
        exec("logger -t webGUI ".escapeshellarg("Unsuccessful login user {$username} from {$remote_addr}"));
        appendToFile($failFile, $time."\n");
    }
}

$boot   = "/boot/config/plugins/dynamix";
$myFile = "case-model.cfg";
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
        background: #070a0f;
        color: #c8d8e8;
        font-family: 'clear-sans', 'Segoe UI', sans-serif;
        margin: 0; padding: 0;
        display: flex;
        justify-content: center;
        align-items: center;
        height: 100vh;
        overflow: hidden;
    }

    /* ── Canvases ── */
    #sky-canvas, #rain-canvas {
        position: fixed;
        inset: 0;
        width: 100%; height: 100%;
        pointer-events: none;
    }
    #sky-canvas  { z-index: 0; }
    #rain-canvas { z-index: 2; }

    /* ── Lightning flash overlay ── */
    #lightning-flash {
        position: fixed;
        inset: 0;
        background: rgba(%%LIGHTNING_RGB%%, 0);
        pointer-events: none;
        z-index: 3;
        transition: background 0.04s;
    }

    /* ── Ground fog ── */
    .fog {
        position: fixed;
        bottom: 0; left: 0; right: 0;
        height: 22vh;
        background: linear-gradient(to top, rgba(10,14,20,0.85) 0%, transparent 100%);
        pointer-events: none;
        z-index: 4;
    }

    /* ── Vignette ── */
    .vignette {
        position: fixed;
        inset: 0;
        background: radial-gradient(ellipse at center, transparent 30%, rgba(4,6,10,0.78) 100%);
        pointer-events: none;
        z-index: 4;
    }

    /* ── Login panel ── */
    #login {
        position: relative;
        z-index: 10;
        width: 400px;
        background: rgba(8, 12, 18, 0.88);
        border: 1px solid rgba(%%ACCENT_RGB%%, 0.22);
        border-radius: 12px;
        overflow: hidden;
        backdrop-filter: blur(20px);
        -webkit-backdrop-filter: blur(20px);
        box-shadow:
            0 0 0 1px rgba(%%ACCENT_RGB%%, 0.06),
            0 12px 60px rgba(0,0,0,0.7),
            inset 0 1px 0 rgba(255,255,255,0.04);
    }

    /* ── Panel top bar ── */
    .panel-top {
        position: relative;
        padding: 1.5rem 1.8rem 1.2rem;
        text-align: center;
        border-bottom: 1px solid rgba(%%ACCENT_RGB%%, 0.1);
        overflow: hidden;
    }

    /* Rain streak on top edge */
    .panel-top::before {
        content: '';
        position: absolute;
        top: 0; left: 0; right: 0;
        height: 2px;
        background: linear-gradient(90deg,
            transparent 0%,
            rgba(%%ACCENT_RGB%%, 0.15) 20%,
            rgba(%%ACCENT_RGB%%, 0.7) 50%,
            rgba(%%ACCENT_RGB%%, 0.15) 80%,
            transparent 100%
        );
    }

    /* ── Storm icon ── */
    .storm-icon {
        display: flex;
        justify-content: center;
        margin-bottom: 0.85rem;
    }

    .storm-icon svg {
        width: 48px; height: 48px;
        filter: drop-shadow(0 0 8px rgba(%%LIGHTNING_RGB%%, 0.5));
    }

    h1 {
        font-size: 1.55rem;
        font-weight: bold;
        color: #dce8f5;
        margin: 0 0 0.15rem;
        letter-spacing: 0.06em;
        text-shadow: 0 0 24px rgba(%%LIGHTNING_RGB%%, 0.3);
    }

    .subtitle {
        font-size: 0.63rem;
        color: rgba(%%ACCENT_RGB%%, 0.45);
        letter-spacing: 0.28em;
        text-transform: uppercase;
        min-height: 1em;
    }

    .subtitle-cursor {
        display: inline-block;
        width: 6px; height: 0.7em;
        background: rgba(%%ACCENT_RGB%%, 0.65);
        margin-left: 1px;
        vertical-align: middle;
        animation: blink 1.1s step-end infinite;
    }

    @keyframes blink {
        0%, 100% { opacity: 1; }
        50%       { opacity: 0; }
    }

    /* ── Form body ── */
    .panel-body {
        padding: 1.5rem 1.8rem 1.6rem;
    }

    .field-label {
        font-size: 0.6rem;
        letter-spacing: 0.2em;
        color: rgba(%%ACCENT_RGB%%, 0.4);
        text-transform: uppercase;
        margin-bottom: 0.3rem;
    }

    .input-row {
        display: flex;
        align-items: center;
        background: rgba(255,255,255,0.025);
        border: 1px solid rgba(%%ACCENT_RGB%%, 0.15);
        border-radius: 7px;
        padding: 0 0.85rem;
        margin-bottom: 1rem;
        transition: border-color 0.2s, box-shadow 0.2s, background 0.2s;
    }

    .input-row:focus-within {
        border-color: rgba(%%ACCENT_RGB%%, 0.55);
        background: rgba(%%ACCENT_RGB%%, 0.04);
        box-shadow: 0 0 0 3px rgba(%%ACCENT_RGB%%, 0.07), 0 0 18px rgba(%%LIGHTNING_RGB%%, 0.08);
    }

    .input-icon {
        color: rgba(%%ACCENT_RGB%%, 0.38);
        font-size: 0.85rem;
        padding-right: 0.6rem;
        flex-shrink: 0;
        user-select: none;
    }

    .input-row input {
        flex: 1;
        background: transparent;
        border: none;
        outline: none;
        color: #cddaeb;
        font-family: 'clear-sans', 'Segoe UI', sans-serif;
        font-size: 0.9rem;
        padding: 0.65rem 0;
        caret-color: %%ACCENT_COLOR%%;
    }

    .input-row input::placeholder { color: rgba(%%ACCENT_RGB%%, 0.18); }

    /* ── Button ── */
    .btn-wrap { width: 100%; margin-top: 0.4rem; }

    .button, .button--small {
        width: 100%;
        background: rgba(%%ACCENT_RGB%%, 0.08);
        color: #cddaeb;
        border: 1px solid rgba(%%ACCENT_RGB%%, 0.35);
        border-radius: 7px;
        padding: 0.72rem 1rem;
        font-size: 0.78rem;
        font-family: 'clear-sans', 'Segoe UI', sans-serif;
        font-weight: bold;
        letter-spacing: 0.18em;
        text-transform: uppercase;
        text-align: center;
        text-decoration: none;
        display: block;
        cursor: pointer;
        transition: all 0.2s;
        position: relative;
        overflow: hidden;
    }

    .button:hover, .button--small:hover {
        background: rgba(%%ACCENT_RGB%%, 0.18);
        border-color: rgba(%%ACCENT_RGB%%, 0.7);
        box-shadow: 0 0 20px rgba(%%LIGHTNING_RGB%%, 0.2), 0 0 6px rgba(%%ACCENT_RGB%%, 0.15);
        color: #fff;
    }

    /* ── Error ── */
    .error {
        color: #ffb3b3;
        font-size: 0.78rem;
        margin-bottom: 0.75rem;
        padding: 0.5rem 0.75rem;
        background: rgba(255,80,80,0.07);
        border: 1px solid rgba(255,80,80,0.2);
        border-radius: 7px;
        text-align: center;
        letter-spacing: 0.03em;
    }

    /* ── Status bar ── */
    .status-bar {
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 0.5rem;
        margin-top: 1.2rem;
        padding-top: 0.9rem;
        border-top: 1px solid rgba(%%ACCENT_RGB%%, 0.08);
        font-size: 0.57rem;
        color: rgba(%%ACCENT_RGB%%, 0.22);
        letter-spacing: 0.12em;
        text-transform: uppercase;
    }

    .status-dot {
        width: 5px; height: 5px;
        border-radius: 50%;
        background: %%ACCENT_COLOR%%;
        flex-shrink: 0;
        animation: statusPulse 2.5s ease-in-out infinite;
    }

    @keyframes statusPulse {
        0%, 100% { opacity: 1; box-shadow: 0 0 5px %%ACCENT_COLOR%%; }
        50%       { opacity: 0.25; box-shadow: none; }
    }

    .recovery {
        display: block;
        text-align: center;
        margin-top: 0.85rem;
        font-size: 0.63rem;
        color: rgba(%%ACCENT_RGB%%, 0.22);
        text-decoration: none;
        letter-spacing: 0.05em;
        transition: color 0.2s;
    }
    .recovery:hover { color: rgba(%%ACCENT_RGB%%, 0.55); }

    .hidden { display: none; }

    [class^="case-"], [class*=" case-"] {
        font-family: 'cases' !important;
        speak: none; font-style: normal; font-weight: normal;
        font-variant: normal; text-transform: none; line-height: 1;
        -webkit-font-smoothing: antialiased; -moz-osx-font-smoothing: grayscale;
    }

    @media (max-width: 500px) {
        #login { width: 92%; }
        .panel-top, .panel-body { padding-left: 1.3rem; padding-right: 1.3rem; }
        h1 { font-size: 1.3rem; }
    }
    </style>
    <link type="text/css" rel="stylesheet" href="<?autov("/webGui/styles/default-cases.css")?>">
    <link type="image/png" rel="shortcut icon" href="/webGui/images/<?=$var['mdColor']?>.png">
</head>

<body>
    <canvas id="sky-canvas"></canvas>
    <canvas id="rain-canvas"></canvas>
    <div id="lightning-flash"></div>
    <div class="fog"></div>
    <div class="vignette"></div>

    <section id="login">
        <div class="panel-top">

            <!-- Storm cloud icon -->
            <div class="storm-icon">
                <svg viewBox="0 0 48 48" fill="none" xmlns="http://www.w3.org/2000/svg">
                    <!-- Cloud body -->
                    <path d="M12 30 C6 30 4 24 8 20 C8 14 14 10 20 12 C22 8 28 6 33 10 C38 10 42 15 40 20 C44 22 44 30 38 30 Z"
                          fill="rgba(%%ACCENT_RGB%%, 0.12)" stroke="rgba(%%ACCENT_RGB%%, 0.5)" stroke-width="1.2"/>
                    <!-- Lightning bolt -->
                    <path d="M26 20 L20 28 L24 28 L18 38 L30 26 L25 26 Z"
                          fill="rgba(%%LIGHTNING_RGB%%, 0.9)" stroke="rgba(%%LIGHTNING_RGB%%, 1)" stroke-width="0.5"
                          style="filter:drop-shadow(0 0 4px rgba(%%LIGHTNING_RGB%%,0.8))"/>
                </svg>
            </div>

            <h1>%%SERVER_NAME%%</h1>
            <div class="subtitle" id="subtitle"><span class="subtitle-cursor"></span></div>
        </div>

        <div class="panel-body">
            <form class="js-removeTimeout" action="/login" method="POST">
                <? if (($twoFactorRequired && !empty($token)) || !$twoFactorRequired) { ?>

                    <? if ($error) echo "<div class='error'>$error</div>"; ?>

                    <div class="field-label">Username</div>
                    <div class="input-row">
                        <span class="input-icon">&#9654;</span>
                        <input name="username" type="text" placeholder="<?=_('Username')?>" autocapitalize="none" autocomplete="off" spellcheck="false" autofocus required>
                    </div>

                    <div class="field-label">Password</div>
                    <div class="input-row">
                        <span class="input-icon">&#9632;</span>
                        <input name="password" type="password" placeholder="<?=_('Password')?>" required>
                    </div>

                    <? if ($twoFactorRequired && !empty($token)) { ?>
                        <input name="token" type="hidden" value="<?= $token ?>">
                    <? } ?>

                    <div class="btn-wrap">
                        <button type="submit" class="button button--small"><?=_('Login')?></button>
                    </div>

                <? } else { ?>
                    <? if ($error) { ?>
                        <div class="error"><?= $error ?></div>
                    <? } else { ?>
                        <div class="error" title="<?= _('Please access this server via the My Servers Dashboard') ?>"><?= _('No 2FA token detected') ?></div>
                    <? } ?>
                    <a href="https://forums.unraid.net/my-servers/" class="button button--small" title="<?=_('Go to My Servers Dashboard')?>"><?=_('Go to My Servers Dashboard')?></a>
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
                <span>Storm warning active — secure connection</span>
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
            const tokenName = '<?=$token?>'.slice(-20);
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

        // ── Shared canvas setup ───────────────────────────────────────────────
        const skyCanvas  = document.getElementById('sky-canvas');
        const rainCanvas = document.getElementById('rain-canvas');
        const skyCtx     = skyCanvas.getContext('2d');
        const rainCtx    = rainCanvas.getContext('2d');
        const flashEl    = document.getElementById('lightning-flash');

        let W, H;
        function resize() {
            W = skyCanvas.width  = rainCanvas.width  = window.innerWidth;
            H = skyCanvas.height = rainCanvas.height = window.innerHeight;
            initClouds();
            initRain();
        }

        // ── Storm clouds ─────────────────────────────────────────────────────
        const CLOUD_COLOR   = 'rgba(%%ACCENT_RGB%%, ';
        const clouds = [];

        function makeCloud(x, y, scale) {
            return { x, y, scale, speed: 0.12 + Math.random() * 0.18, alpha: 0.55 + Math.random() * 0.35 };
        }

        function initClouds() {
            clouds.length = 0;
            for (let i = 0; i < 7; i++) {
                clouds.push(makeCloud(
                    Math.random() * W * 1.4 - W * 0.2,
                    Math.random() * H * 0.45,
                    0.6 + Math.random() * 1.2
                ));
            }
        }

        function drawCloud(ctx, x, y, scale, alpha) {
            ctx.save();
            ctx.globalAlpha = alpha;
            ctx.translate(x, y);
            ctx.scale(scale, scale);

            // multi-puff cloud shape
            const puffs = [
                [0,   0,  60],
                [-55, 18, 45],
                [55,  18, 45],
                [-28, -10, 38],
                [28,  -10, 38],
                [-80, 28, 32],
                [80,  28, 32],
            ];
            ctx.beginPath();
            for (const [px, py, pr] of puffs) {
                ctx.moveTo(px + pr, py);
                ctx.arc(px, py, pr, 0, Math.PI * 2);
            }
            const grad = ctx.createRadialGradient(0, -5, 5, 0, 10, 90);
            grad.addColorStop(0, `rgba(%%ACCENT_RGB%%, ${alpha * 0.55})`);
            grad.addColorStop(0.5, `rgba(%%ACCENT_RGB%%, ${alpha * 0.28})`);
            grad.addColorStop(1,   `rgba(%%ACCENT_RGB%%, 0)`);
            ctx.fillStyle = grad;
            ctx.fill();
            ctx.restore();
        }

        // ── Rain drops ───────────────────────────────────────────────────────
        const drops = [];
        const DROP_COUNT = 280;

        function initRain() {
            drops.length = 0;
            for (let i = 0; i < DROP_COUNT; i++) {
                drops.push(newDrop(true));
            }
        }

        function newDrop(scatter) {
            const speed  = 14 + Math.random() * 10;
            const angle  = 0.28; // slight wind angle
            return {
                x:     Math.random() * (W + 200) - 100,
                y:     scatter ? Math.random() * H : -10,
                len:   12 + Math.random() * 18,
                speed,
                vx:    Math.sin(angle) * speed * 0.35,
                vy:    Math.cos(angle) * speed,
                alpha: 0.12 + Math.random() * 0.25,
                width: 0.5 + Math.random() * 0.8,
            };
        }

        function drawRain() {
            rainCtx.clearRect(0, 0, W, H);
            rainCtx.lineCap = 'round';
            for (const d of drops) {
                rainCtx.beginPath();
                rainCtx.globalAlpha = d.alpha;
                rainCtx.strokeStyle = `rgba(%%ACCENT_RGB%%, 1)`;
                rainCtx.lineWidth   = d.width;
                rainCtx.moveTo(d.x, d.y);
                rainCtx.lineTo(d.x - d.vx * (d.len / d.speed), d.y - d.vy * (d.len / d.speed));
                rainCtx.stroke();

                // splash at bottom
                if (d.y > H - 4) {
                    rainCtx.globalAlpha = d.alpha * 0.5;
                    rainCtx.beginPath();
                    rainCtx.arc(d.x, H - 2, 2 + Math.random() * 2, 0, Math.PI * 2);
                    rainCtx.strokeStyle = `rgba(%%ACCENT_RGB%%, 0.3)`;
                    rainCtx.lineWidth = 0.5;
                    rainCtx.stroke();
                }

                d.x += d.vx;
                d.y += d.vy;
                if (d.y > H + 10 || d.x > W + 100 || d.x < -100) {
                    Object.assign(d, newDrop(false));
                }
            }
            rainCtx.globalAlpha = 1;
        }

        // ── Lightning system ─────────────────────────────────────────────────
        let nextStrike = 2000 + Math.random() * 4000;
        let lastStrikeTime = 0;
        let strikeActive   = false;
        let strikePhase    = 0; // 0=idle, 1=bolt+flash, 2=fade
        let strikeTimer    = 0;
        let boltPoints     = [];

        const LIGHTNING_COLOR = 'rgba(%%LIGHTNING_RGB%%,';

        function buildBolt(sx, sy) {
            const pts = [{x: sx, y: sy}];
            let cx = sx, cy = sy;
            const segments = 12 + Math.floor(Math.random() * 8);
            for (let i = 0; i < segments; i++) {
                cx += (Math.random() - 0.5) * 80;
                cy += H / segments * (0.6 + Math.random() * 0.8);
                pts.push({x: cx, y: cy});
                if (cy > H * 0.75) break;
            }
            return pts;
        }

        function drawBolt(pts, alpha) {
            if (!pts.length) return;
            // glow pass
            skyCtx.save();
            skyCtx.shadowBlur = 0;
            for (let pass = 0; pass < 3; pass++) {
                const w = [6, 3, 1.2][pass];
                const a = [alpha * 0.15, alpha * 0.35, alpha][pass];
                skyCtx.beginPath();
                skyCtx.moveTo(pts[0].x, pts[0].y);
                for (let i = 1; i < pts.length; i++) skyCtx.lineTo(pts[i].x, pts[i].y);
                skyCtx.strokeStyle = `rgba(%%LIGHTNING_RGB%%, ${a})`;
                skyCtx.lineWidth   = w;
                skyCtx.lineCap     = 'round';
                skyCtx.lineJoin    = 'round';
                skyCtx.stroke();
            }
            skyCtx.restore();
        }

        function triggerStrike() {
            strikeActive = true;
            strikePhase  = 1;
            strikeTimer  = 0;
            boltPoints   = buildBolt(W * 0.15 + Math.random() * W * 0.7, 0);
        }

        // ── Sky draw loop ────────────────────────────────────────────────────
        function drawSky(ts) {
            skyCtx.clearRect(0, 0, W, H);

            // Dark stormy sky gradient
            const skyGrad = skyCtx.createLinearGradient(0, 0, 0, H);
            skyGrad.addColorStop(0,   '#04060a');
            skyGrad.addColorStop(0.5, '#080d14');
            skyGrad.addColorStop(1,   '#0d1520');
            skyCtx.fillStyle = skyGrad;
            skyCtx.fillRect(0, 0, W, H);

            // Move and draw clouds
            for (const c of clouds) {
                c.x += c.speed;
                if (c.x - 150 * c.scale > W) c.x = -150 * c.scale;
                drawCloud(skyCtx, c.x, c.y, c.scale, c.alpha);
            }

            // Lightning
            if (strikeActive) {
                strikeTimer += 16;
                if (strikePhase === 1) {
                    const alpha = Math.max(0, 1 - strikeTimer / 180);
                    drawBolt(boltPoints, alpha);
                    // screen flash
                    const flashAlpha = Math.max(0, 0.22 - strikeTimer / 800);
                    flashEl.style.background = `rgba(%%LIGHTNING_RGB%%, ${flashAlpha})`;
                    if (strikeTimer > 180) {
                        strikePhase = 2;
                        strikeTimer = 0;
                        // chance of a second quick flash
                        if (Math.random() > 0.5) {
                            setTimeout(() => {
                                boltPoints = buildBolt(boltPoints[0].x + (Math.random()-0.5)*60, 0);
                                strikePhase = 1;
                                strikeTimer = 0;
                            }, 80 + Math.random() * 100);
                        }
                    }
                } else {
                    flashEl.style.background = `rgba(%%LIGHTNING_RGB%%, 0)`;
                    if (strikeTimer > 200) {
                        strikeActive = false;
                        nextStrike = 1500 + Math.random() * 5000;
                        lastStrikeTime = ts;
                    }
                }
            } else {
                if (ts - lastStrikeTime > nextStrike) triggerStrike();
                flashEl.style.background = `rgba(%%LIGHTNING_RGB%%, 0)`;
            }
        }

        // ── Main loop ─────────────────────────────────────────────────────────
        function loop(ts) {
            drawSky(ts);
            drawRain();
            requestAnimationFrame(loop);
        }

        resize();
        requestAnimationFrame(loop);
        window.addEventListener('resize', resize);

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
        setTimeout(typeWriter, 700);

    })();
    </script>
</body>
</html>
