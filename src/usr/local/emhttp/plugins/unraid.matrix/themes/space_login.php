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
            unset ($fails[$key]);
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
function isWildcardCert(): bool {
    global $server_name;
    return endsWith($server_name, '.myunraid.net');
}
function isLocalAccess(): bool {
    global $nginx, $server_name;
    return isWildcardCert() && $nginx['NGINX_LANFQDN'] === $server_name;
}
function isRemoteAccess(): bool {
    global $nginx, $server_name;
    return isWildcardCert() && $nginx['NGINX_WANFQDN'] === $server_name;
}
function isLocalTwoFactorEnabled(): bool {
    global $nginx, $my_servers;
    return $nginx['NGINX_USESSL'] === "auto" && ($my_servers['local']['2Fa']??'') === 'yes';
}
function isRemoteTwoFactorEnabled(): bool {
    global $my_servers;
    return ($my_servers['remote']['2Fa']??'') === 'yes';
}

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
        background: #00000f;
        color: %%ACCENT_COLOR%%;
        font-family: 'clear-sans', 'Segoe UI', sans-serif;
        margin: 0;
        padding: 0;
        display: flex;
        justify-content: center;
        align-items: center;
        height: 100vh;
        overflow: hidden;
    }

    /* ── Star field canvas ── */
    #star-canvas {
        position: fixed;
        inset: 0;
        width: 100%; height: 100%;
        z-index: 0;
        pointer-events: none;
    }

    /* ── Nebula layers ── */
    .nebula {
        position: fixed;
        inset: 0;
        z-index: 1;
        pointer-events: none;
        background:
            radial-gradient(ellipse 60% 40% at 20% 50%, rgba(%%NEBULA_RGB%%, 0.12) 0%, transparent 70%),
            radial-gradient(ellipse 50% 60% at 80% 30%, rgba(%%NEBULA2_RGB%%, 0.10) 0%, transparent 65%),
            radial-gradient(ellipse 40% 50% at 55% 80%, rgba(%%NEBULA_RGB%%, 0.07) 0%, transparent 60%);
    }

    /* ── Vignette ── */
    .vignette {
        position: fixed;
        inset: 0;
        background: radial-gradient(ellipse at center, transparent 35%, rgba(0,0,8,0.75) 100%);
        pointer-events: none;
        z-index: 2;
    }

    /* ── Login panel ── */
    @keyframes panelFloat {
        0%, 100% { transform: translateY(0px); }
        50%       { transform: translateY(-6px); }
    }

    #login {
        position: relative;
        z-index: 10;
        width: 400px;
        background: rgba(2, 2, 18, 0.82);
        border: 1px solid rgba(%%ACCENT_RGB%%, 0.3);
        border-radius: 16px;
        overflow: hidden;
        backdrop-filter: blur(18px);
        -webkit-backdrop-filter: blur(18px);
        box-shadow:
            0 0 0 1px rgba(%%ACCENT_RGB%%, 0.08),
            0 8px 48px rgba(0, 0, 0, 0.6),
            0 0 80px rgba(%%NEBULA_RGB%%, 0.08),
            inset 0 1px 0 rgba(255,255,255,0.05);
        animation: panelFloat 8s ease-in-out infinite;
    }

    /* ── Panel header with nebula bar ── */
    .panel-header {
        position: relative;
        padding: 1.6rem 1.8rem 1.2rem;
        text-align: center;
        border-bottom: 1px solid rgba(%%ACCENT_RGB%%, 0.1);
        overflow: hidden;
    }

    .panel-header::before {
        content: '';
        position: absolute;
        top: 0; left: 0; right: 0;
        height: 3px;
        background: linear-gradient(90deg,
            transparent,
            rgba(%%NEBULA_RGB%%, 0.6),
            rgba(%%ACCENT_RGB%%, 0.9),
            rgba(%%NEBULA2_RGB%%, 0.6),
            transparent
        );
    }

    /* ── Orbit icon ── */
    .orbit-wrap {
        display: flex;
        justify-content: center;
        margin-bottom: 0.9rem;
    }

    .orbit {
        position: relative;
        width: 52px;
        height: 52px;
    }

    .orbit-ring {
        position: absolute;
        inset: 0;
        border-radius: 50%;
        border: 1px solid rgba(%%ACCENT_RGB%%, 0.25);
        animation: spin 12s linear infinite;
    }

    .orbit-ring::after {
        content: '';
        position: absolute;
        top: -3px;
        left: 50%;
        transform: translateX(-50%);
        width: 6px;
        height: 6px;
        border-radius: 50%;
        background: %%ACCENT_COLOR%%;
        box-shadow: 0 0 8px %%ACCENT_COLOR%%;
    }

    .orbit-core {
        position: absolute;
        inset: 10px;
        border-radius: 50%;
        background: radial-gradient(circle, rgba(%%ACCENT_RGB%%, 0.35) 0%, rgba(%%NEBULA_RGB%%, 0.15) 60%, transparent 100%);
        border: 1px solid rgba(%%ACCENT_RGB%%, 0.4);
        box-shadow: 0 0 16px rgba(%%ACCENT_RGB%%, 0.3), inset 0 0 12px rgba(%%NEBULA_RGB%%, 0.2);
    }

    @keyframes spin {
        from { transform: rotate(0deg); }
        to   { transform: rotate(360deg); }
    }

    h1 {
        font-size: 1.55rem;
        font-weight: bold;
        color: #fff;
        margin: 0 0 0.15rem;
        letter-spacing: 0.08em;
        text-shadow: 0 0 20px rgba(%%ACCENT_RGB%%, 0.5);
    }

    .subtitle {
        font-size: 0.65rem;
        color: rgba(%%ACCENT_RGB%%, 0.5);
        letter-spacing: 0.3em;
        text-transform: uppercase;
        min-height: 1em;
    }

    .subtitle-cursor {
        display: inline-block;
        width: 6px;
        height: 0.7em;
        background: rgba(%%ACCENT_RGB%%, 0.7);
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
        color: rgba(%%ACCENT_RGB%%, 0.45);
        text-transform: uppercase;
        margin-bottom: 0.3rem;
    }

    .input-row {
        display: flex;
        align-items: center;
        background: rgba(255, 255, 255, 0.03);
        border: 1px solid rgba(%%ACCENT_RGB%%, 0.18);
        border-radius: 8px;
        padding: 0 0.85rem;
        margin-bottom: 1rem;
        transition: border-color 0.25s, box-shadow 0.25s, background 0.25s;
    }

    .input-row:focus-within {
        border-color: rgba(%%ACCENT_RGB%%, 0.6);
        background: rgba(%%ACCENT_RGB%%, 0.04);
        box-shadow: 0 0 0 3px rgba(%%ACCENT_RGB%%, 0.08), 0 0 20px rgba(%%NEBULA_RGB%%, 0.1);
    }

    .input-icon {
        color: rgba(%%ACCENT_RGB%%, 0.4);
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
        color: #e8eaff;
        font-family: 'clear-sans', 'Segoe UI', sans-serif;
        font-size: 0.9rem;
        padding: 0.65rem 0;
        caret-color: %%ACCENT_COLOR%%;
    }

    .input-row input::placeholder { color: rgba(%%ACCENT_RGB%%, 0.18); }

    /* ── Submit button ── */
    .btn-wrap { width: 100%; margin-top: 0.4rem; }

    .button, .button--small {
        width: 100%;
        background: linear-gradient(135deg, rgba(%%NEBULA_RGB%%, 0.25), rgba(%%ACCENT_RGB%%, 0.2));
        color: #fff;
        border: 1px solid rgba(%%ACCENT_RGB%%, 0.45);
        border-radius: 8px;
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
        transition: all 0.25s;
        position: relative;
        overflow: hidden;
    }

    .button::after, .button--small::after {
        content: '';
        position: absolute;
        inset: 0;
        background: linear-gradient(135deg, rgba(%%NEBULA_RGB%%, 0.35), rgba(%%ACCENT_RGB%%, 0.3));
        opacity: 0;
        transition: opacity 0.25s;
    }

    .button:hover::after, .button--small:hover::after { opacity: 1; }

    .button:hover, .button--small:hover {
        border-color: rgba(%%ACCENT_RGB%%, 0.8);
        box-shadow: 0 0 24px rgba(%%NEBULA_RGB%%, 0.3), 0 0 8px rgba(%%ACCENT_RGB%%, 0.2);
        color: #fff;
    }

    /* ── Error ── */
    .error {
        color: #ffaaaa;
        font-size: 0.78rem;
        margin-bottom: 0.75rem;
        padding: 0.5rem 0.75rem;
        background: rgba(255, 80, 80, 0.07);
        border: 1px solid rgba(255, 80, 80, 0.2);
        border-radius: 8px;
        text-align: center;
        letter-spacing: 0.03em;
    }

    /* ── Footer status ── */
    .status-bar {
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 0.5rem;
        margin-top: 1.2rem;
        padding-top: 0.9rem;
        border-top: 1px solid rgba(%%ACCENT_RGB%%, 0.08);
        font-size: 0.57rem;
        color: rgba(%%ACCENT_RGB%%, 0.25);
        letter-spacing: 0.12em;
        text-transform: uppercase;
    }

    .status-dot {
        width: 5px; height: 5px;
        border-radius: 50%;
        background: %%ACCENT_COLOR%%;
        flex-shrink: 0;
        animation: pulse 3s ease-in-out infinite;
    }

    @keyframes pulse {
        0%, 100% { opacity: 1; box-shadow: 0 0 5px %%ACCENT_COLOR%%; }
        50%       { opacity: 0.3; box-shadow: none; }
    }

    .recovery {
        display: block;
        text-align: center;
        margin-top: 0.85rem;
        font-size: 0.63rem;
        color: rgba(%%ACCENT_RGB%%, 0.25);
        text-decoration: none;
        letter-spacing: 0.05em;
        transition: color 0.2s;
    }
    .recovery:hover { color: rgba(%%ACCENT_RGB%%, 0.6); }

    .hidden { display: none; }

    [class^="case-"], [class*=" case-"] {
        font-family: 'cases' !important;
        speak: none;
        font-style: normal;
        font-weight: normal;
        font-variant: normal;
        text-transform: none;
        line-height: 1;
        -webkit-font-smoothing: antialiased;
        -moz-osx-font-smoothing: grayscale;
    }

    @media (max-width: 500px) {
        #login { width: 92%; }
        .panel-header, .panel-body { padding-left: 1.3rem; padding-right: 1.3rem; }
    }
    </style>
    <link type="text/css" rel="stylesheet" href="<?autov("/webGui/styles/default-cases.css")?>">
    <link type="image/png" rel="shortcut icon" href="/webGui/images/<?=$var['mdColor']?>.png">
</head>

<body>
    <canvas id="star-canvas"></canvas>
    <div class="nebula"></div>
    <div class="vignette"></div>

    <section id="login">
        <div class="panel-header">
            <div class="orbit-wrap">
                <div class="orbit">
                    <div class="orbit-ring"></div>
                    <div class="orbit-core"></div>
                </div>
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
                        <input name="token" type="hidden" value="<?= htmlspecialchars((string)$token, ENT_QUOTES, 'UTF-8') ?>">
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
                    <a href="https://forums.unraid.net/my-servers/" class="button button--small" title="<?=_('Go to My Servers Dashboard')?>"><?=_('Go to My Servers Dashboard')?></a>
                </div>
            <? } ?>

            <div class="status-bar">
                <div class="status-dot"></div>
                <span>Secure uplink established</span>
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

        // ── Star field ──────────────────────────────────────────────────────
        const canvas = document.getElementById('star-canvas');
        const ctx = canvas.getContext('2d');
        let stars = [];

        function initStars() {
            canvas.width  = window.innerWidth;
            canvas.height = window.innerHeight;
            stars = [];
            const count = Math.floor((canvas.width * canvas.height) / 3000);
            for (let i = 0; i < count; i++) {
                stars.push({
                    x: Math.random() * canvas.width,
                    y: Math.random() * canvas.height,
                    r: Math.random() * 1.4 + 0.2,
                    alpha: Math.random() * 0.7 + 0.2,
                    speed: Math.random() * 0.004 + 0.001,
                    phase: Math.random() * Math.PI * 2,
                    // a handful of stars get a colour tint
                    tint: Math.random() > 0.85
                        ? (Math.random() > 0.5 ? '%%ACCENT_RGB%%' : '%%NEBULA_RGB%%')
                        : '255,255,255'
                });
            }
        }

        // shooting star state
        let shoot = null;
        function maybeShoot(ts) {
            if (!shoot && Math.random() < 0.003) {
                shoot = {
                    x: Math.random() * canvas.width * 0.7,
                    y: Math.random() * canvas.height * 0.4,
                    len: 120 + Math.random() * 80,
                    speed: 8 + Math.random() * 6,
                    angle: Math.PI / 5 + (Math.random() - 0.5) * 0.3,
                    life: 1.0
                };
            }
        }

        function drawShoot() {
            if (!shoot) return;
            const ex = shoot.x + Math.cos(shoot.angle) * shoot.len;
            const ey = shoot.y + Math.sin(shoot.angle) * shoot.len;
            const grad = ctx.createLinearGradient(shoot.x, shoot.y, ex, ey);
            grad.addColorStop(0, `rgba(255,255,255,0)`);
            grad.addColorStop(0.5, `rgba(%%ACCENT_RGB%%,${shoot.life * 0.8})`);
            grad.addColorStop(1, `rgba(255,255,255,${shoot.life})`);
            ctx.beginPath();
            ctx.moveTo(shoot.x, shoot.y);
            ctx.lineTo(ex, ey);
            ctx.strokeStyle = grad;
            ctx.lineWidth = 1.5;
            ctx.stroke();
            shoot.x += Math.cos(shoot.angle) * shoot.speed;
            shoot.y += Math.sin(shoot.angle) * shoot.speed;
            shoot.life -= 0.022;
            if (shoot.life <= 0) shoot = null;
        }

        let lastTs = 0;
        function draw(ts) {
            ctx.clearRect(0, 0, canvas.width, canvas.height);
            const t = ts * 0.001;
            for (const s of stars) {
                const a = s.alpha * (0.6 + 0.4 * Math.sin(t * s.speed * 6 + s.phase));
                ctx.beginPath();
                ctx.arc(s.x, s.y, s.r, 0, Math.PI * 2);
                ctx.fillStyle = `rgba(${s.tint},${a})`;
                ctx.fill();
            }
            maybeShoot(ts);
            drawShoot();
            requestAnimationFrame(draw);
        }

        initStars();
        requestAnimationFrame(draw);
        window.addEventListener('resize', initStars);

        // ── Typewriter subtitle ──────────────────────────────────────────────
        const subtitleEl = document.getElementById('subtitle');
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
