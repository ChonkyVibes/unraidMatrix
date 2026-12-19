<?php
// Included in login.php

// Only start a session to check if they have a cookie that looks like our session
$server_name = strtok($_SERVER['HTTP_HOST'],":");
if (!empty($_COOKIE['unraid_'.md5($server_name)])) {
    // Start the session so we can check if $_SESSION has data
    if (session_status()==PHP_SESSION_NONE) session_start();

    // Check if the user is already logged in
    if ($_SESSION && !empty($_SESSION['unraid_user'])) {
        // Redirect the user to the start page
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

// Source: https://stackoverflow.com/a/2524761
function isValidTimeStamp($timestamp)
{
    return ((string) (int) $timestamp === $timestamp)
        && ($timestamp <= PHP_INT_MAX)
        && ($timestamp >= ~PHP_INT_MAX);
}

function cleanupFails(string $failFile, int $time): int {
    global $cooldown;

    // Read existing fails
    @mkdir(dirname($failFile), 0755);
    $failText = readFromFile($failFile);
    $fails = explode("\n", trim($failText));

    // Remove entries older than $cooldown minutes, and entries that are not timestamps
    $updateFails = false;
    foreach ((array) $fails as $key => $value) {
        if ( !isValidTimeStamp($value) || ($time - $value > $cooldown) || ($value > $time) ) {
            unset ($fails[$key]);
            $updateFails = true;
        }
    }

    // Save fails to disk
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
        curl_setopt($curlClient, CURLOPT_POSTFIELDS, json_encode([
            'username' => $username,
            'token' => $token
        ]));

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
    @font-face{font-family:clear-sans;font-weight:normal;font-style:normal; src:url('/webGui/styles/clear-sans.woff?v=20220513') format('woff')}
    @font-face{font-family:clear-sans;font-weight:bold;font-style:normal; src:url('/webGui/styles/clear-sans-bold.woff?v=20220513') format('woff')}
    @font-face{font-family:clear-sans;font-weight:normal;font-style:italic; src:url('/webGui/styles/clear-sans-italic.woff?v=20220513') format('woff')}
    @font-face{font-family:clear-sans;font-weight:bold;font-style:italic; src:url('/webGui/styles/clear-sans-bold-italic.woff?v=20220513') format('woff')}
    @font-face{font-family:bitstream;font-weight:normal;font-style:normal; src:url('/webGui/styles/bitstream.woff?v=20220513') format('woff')}
    @font-face{font-family:bitstream;font-weight:bold;font-style:normal; src:url('/webGui/styles/bitstream-bold.woff?v=20220513') format('woff')}
    @font-face{font-family:bitstream;font-weight:normal;font-style:italic; src:url('/webGui/styles/bitstream-italic.woff?v=20220513') format('woff')}
    @font-face{font-family:bitstream;font-weight:bold;font-style:italic; src:url('/webGui/styles/bitstream-bold-italic.woff?v=20220513') format('woff')}

    *, *::before, *::after { box-sizing: border-box; }

    body {
        background: #0b0221;
        color: #f6e9ff;
        font-family: clear-sans, 'Trebuchet MS', 'Segoe UI', sans-serif;
        margin: 0; padding: 0;
        display: flex; justify-content: center; align-items: center;
        height: 100vh; overflow: hidden;
    }
    #synth-canvas { position: fixed; inset: 0; width: 100%; height: 100%; z-index: 0; pointer-events: none; }
    .scan {
        position: fixed; inset: 0; pointer-events: none; z-index: 2;
        background: repeating-linear-gradient(to bottom, transparent 0, transparent 3px, rgba(0,0,0,0.12) 3px, rgba(0,0,0,0.12) 4px);
    }
    @keyframes neon {
        0%, 100% { box-shadow: 0 0 22px rgba(%%ACCENT_RGB%%, 0.45), 0 0 60px rgba(%%GRID_RGB%%, 0.12), inset 0 0 22px rgba(%%ACCENT_RGB%%, 0.08); }
        50%      { box-shadow: 0 0 34px rgba(%%ACCENT_RGB%%, 0.65), 0 0 80px rgba(%%GRID_RGB%%, 0.2), inset 0 0 28px rgba(%%ACCENT_RGB%%, 0.12); }
    }
    #login {
        position: relative; z-index: 10; width: 380px; margin-top: -6vh;
        padding: 2rem 1.9rem 1.5rem;
        background: linear-gradient(180deg, rgba(26, 8, 58, 0.66), rgba(12, 3, 32, 0.82));
        border: 1px solid rgba(%%ACCENT_RGB%%, 0.65);
        border-radius: 14px;
        backdrop-filter: blur(10px); -webkit-backdrop-filter: blur(10px);
        animation: neon 3.5s ease-in-out infinite;
        display: flex; flex-direction: column; align-items: center;
    }
    #login::before {
        content: ''; position: absolute; left: 12%; right: 12%; top: -1px; height: 2px; border-radius: 2px;
        background: linear-gradient(90deg, transparent, %%ACCENT_COLOR%%, %%GRID_COLOR%%, transparent);
    }
    h1 {
        margin: 0 0 0.3rem; text-align: center; font-size: 2rem; line-height: 1.1;
        font-family: 'Trebuchet MS', 'Arial Black', sans-serif; font-weight: 800; font-style: italic;
        text-transform: uppercase; letter-spacing: 0.04em;
        background: linear-gradient(180deg, #ffffff 0%, #ffe3f7 42%, %%ACCENT_COLOR%% 58%, #6a2cff 100%);
        -webkit-background-clip: text; background-clip: text; color: transparent;
        filter: drop-shadow(0 0 10px rgba(%%ACCENT_RGB%%, 0.55));
    }
    .subtitle {
        font-size: 0.72rem; letter-spacing: 0.32em; text-transform: uppercase; margin-bottom: 1.6rem; min-height: 1em;
        color: %%GRID_COLOR%%; text-shadow: 0 0 10px rgba(%%GRID_RGB%%, 0.7);
    }
    .subtitle-cursor { display: inline-block; width: 2px; height: 0.95em; margin-left: 3px; vertical-align: middle; background: %%GRID_COLOR%%; animation: blink 1s step-end infinite; }
    @keyframes blink { 0%, 100% { opacity: 1; } 50% { opacity: 0; } }
    .field-label { font-size: 0.62rem; letter-spacing: 0.22em; text-transform: uppercase; color: rgba(%%GRID_RGB%%, 0.75); margin-bottom: 0.35rem; }
    .input-row {
        display: flex; align-items: center; margin-bottom: 1.05rem; padding: 0 0.8rem;
        background: rgba(0, 0, 0, 0.32); border: 1px solid rgba(%%ACCENT_RGB%%, 0.3); border-radius: 8px;
        transition: border-color 0.2s, box-shadow 0.2s;
    }
    .input-row:focus-within { border-color: %%GRID_COLOR%%; box-shadow: 0 0 0 3px rgba(%%GRID_RGB%%, 0.15), 0 0 18px rgba(%%GRID_RGB%%, 0.35); }
    .input-prompt { color: %%ACCENT_COLOR%%; padding-right: 0.55rem; user-select: none; }
    .input-row input {
        flex: 1; background: transparent; border: none; outline: none; padding: 0.68rem 0;
        color: #fff; caret-color: %%GRID_COLOR%%; font-family: inherit; font-size: 0.95rem;
    }
    .input-row input::placeholder { color: rgba(246, 233, 255, 0.3); }
    .btn-wrap { width: 100%; margin-top: 0.55rem; }
    .button, .button--small {
        display: block; width: 100%; padding: 0.78rem 1rem; cursor: pointer; text-align: center; text-decoration: none;
        border: none; border-radius: 8px; color: #fff;
        background: linear-gradient(90deg, %%ACCENT_COLOR%%, #8a2be2 55%, %%GRID_COLOR%%);
        font-family: 'Trebuchet MS', sans-serif; font-size: 0.85rem; font-weight: 800; font-style: italic; letter-spacing: 0.24em; text-transform: uppercase;
        text-shadow: 0 1px 6px rgba(0,0,0,0.35);
        box-shadow: 0 4px 22px rgba(%%ACCENT_RGB%%, 0.35);
        transition: transform 0.15s, box-shadow 0.15s, filter 0.15s;
    }
    .button:hover, .button--small:hover { transform: translateY(-1px); filter: brightness(1.12); box-shadow: 0 6px 30px rgba(%%ACCENT_RGB%%, 0.55), 0 0 22px rgba(%%GRID_RGB%%, 0.35); }
    .error {
        color: #ffb3c8; font-size: 0.8rem; margin-bottom: 0.8rem; padding: 0.55rem 0.8rem; text-align: center;
        background: rgba(255, 45, 110, 0.12); border: 1px solid rgba(255, 45, 110, 0.4); border-radius: 8px;
    }
    .status-bar {
        display: flex; align-items: center; justify-content: center; gap: 0.5rem; width: 100%; margin-top: 1.3rem; padding-top: 0.9rem;
        border-top: 1px solid rgba(%%ACCENT_RGB%%, 0.18); font-size: 0.6rem; letter-spacing: 0.2em; text-transform: uppercase;
        color: rgba(246, 233, 255, 0.45);
    }
    .status-led { width: 6px; height: 6px; border-radius: 50%; background: %%GRID_COLOR%%; box-shadow: 0 0 8px %%GRID_COLOR%%; }
    .recovery { display: block; text-align: center; margin-top: 0.9rem; font-size: 0.68rem; color: rgba(246, 233, 255, 0.4); text-decoration: none; }
    .recovery:hover { color: %%GRID_COLOR%%; }
    @media (max-width: 500px) { #login { width: 92%; padding: 1.6rem 1.2rem 1.2rem; } h1 { font-size: 1.55rem; } }

    .form { width: 100%; display: flex; flex-direction: column; }
    .hidden { display: none; }
    [class^="case-"], [class*=" case-"] {
        font-family: 'cases' !important; speak: none; font-style: normal; font-weight: normal;
        font-variant: normal; text-transform: none; line-height: 1;
        -webkit-font-smoothing: antialiased; -moz-osx-font-smoothing: grayscale;
    }
    </style>
    <link type="text/css" rel="stylesheet" href="<?autov("/webGui/styles/default-cases.css")?>">
    <link type="image/png" rel="shortcut icon" href="/webGui/images/<?=$var['mdColor']?>.png">
</head>

<body>
    <canvas id="synth-canvas"></canvas>
    <div class="scan"></div>

    <section id="login">
            <h1>%%SERVER_NAME%%</h1>
            <div class="subtitle" id="subtitle"><span class="subtitle-cursor"></span></div>

            <div class="form">
                <form class="js-removeTimeout" action="/login" method="POST">
                    <? if (($twoFactorRequired && !empty($token)) || !$twoFactorRequired) { ?>

                        <? if ($error) echo "<div class='error'>$error</div>"; ?>

                        <div class="field-label">Username</div>
                        <div class="input-row">
                            <span class="input-prompt">&#9656;</span>
                            <input name="username" type="text" placeholder="<?=_('Username')?>" autocapitalize="none" autocomplete="off" spellcheck="false" autofocus required>
                        </div>

                        <div class="field-label">Password</div>
                        <div class="input-row">
                            <span class="input-prompt">&#9656;</span>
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
                    <div class="status-led"></div>
                    <span>Outrun mode &middot; online</span>
                </div>
            </div>

            <? if (($twoFactorRequired && !empty($token)) || !$twoFactorRequired) { ?>
                <a href="https://docs.unraid.net/go/lost-root-password/" target="_blank" class="recovery js-removeTimeout"><?=_('Password recovery')?></a>
            <? } ?>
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
        const canvas = document.getElementById('synth-canvas');
        const ctx = canvas.getContext('2d');
        let W, H, horizon, stars = [], mountains = [];

        function ridge(seed, height, rough) {
            const pts = [];
            let y = height;
            for (let x = 0; x <= 1.0001; x += 0.025) {
                y += (Math.sin(x * 23 + seed) + Math.sin(x * 51 + seed * 2)) * rough;
                y = Math.max(height * 0.3, Math.min(height * 1.4, y));
                pts.push([x, y]);
            }
            return pts;
        }
        function init() {
            W = canvas.width = window.innerWidth;
            H = canvas.height = window.innerHeight;
            horizon = Math.round(H * 0.6);
            stars = Array.from({ length: 140 }, () => ({ x: Math.random() * W, y: Math.random() * horizon * 0.85, r: Math.random() * 1.3 + 0.2, p: Math.random() * 6.28 }));
            mountains = [ridge(1.7, H * 0.13, H * 0.012), ridge(4.1, H * 0.08, H * 0.01)];
        }

        let t = 0;
        function draw() {
            t += 1;
            // sky
            const sky = ctx.createLinearGradient(0, 0, 0, horizon);
            sky.addColorStop(0, '#0b0221');
            sky.addColorStop(0.55, '#2a0b52');
            sky.addColorStop(1, 'rgba(%%ACCENT_RGB%%, 0.55)');
            ctx.fillStyle = sky;
            ctx.fillRect(0, 0, W, horizon);

            for (const s of stars) {
                const a = 0.35 + 0.45 * Math.sin(t * 0.03 + s.p);
                ctx.fillStyle = `rgba(255,255,255,${a})`;
                ctx.beginPath(); ctx.arc(s.x, s.y, s.r, 0, 6.28); ctx.fill();
            }

            // striped sun
            const R = Math.min(W, H) * 0.34, cx = W / 2, cy = horizon - R * 0.3;
            const sun = ctx.createLinearGradient(0, cy - R, 0, cy + R);
            sun.addColorStop(0, '#ffe66d');
            sun.addColorStop(0.5, '#ff8a3d');
            sun.addColorStop(1, '%%ACCENT_COLOR%%');
            ctx.save();
            ctx.shadowColor = 'rgba(%%ACCENT_RGB%%, 0.8)';
            ctx.shadowBlur = 60;
            ctx.beginPath(); ctx.arc(cx, cy, R, 0, 6.28); ctx.fillStyle = sun; ctx.fill();
            ctx.restore();
            ctx.fillStyle = '#2a0b52';
            const shift = (t * 0.35) % (R * 0.085);
            for (let i = 0; i < 12; i++) {
                const y = cy + R * 0.02 + i * (R * 0.085) + shift;
                const h = 2 + i * 1.6;
                if (y > cy + R) break;
                ctx.fillRect(cx - R, y, R * 2, h);
            }

            // mountains
            [['#16063a', 'rgba(%%ACCENT_RGB%%, 0.55)'], ['#0d0326', 'rgba(%%GRID_RGB%%, 0.45)']].forEach(([fill, edge], i) => {
                const m = mountains[i];
                ctx.beginPath(); ctx.moveTo(0, horizon);
                m.forEach(([x, y]) => ctx.lineTo(x * W, horizon - y));
                ctx.lineTo(W, horizon); ctx.closePath();
                ctx.fillStyle = fill; ctx.fill();
                ctx.beginPath();
                m.forEach(([x, y], j) => j ? ctx.lineTo(x * W, horizon - y) : ctx.moveTo(x * W, horizon - y));
                ctx.strokeStyle = edge; ctx.lineWidth = 1.2; ctx.stroke();
            });

            // floor + grid
            const floor = ctx.createLinearGradient(0, horizon, 0, H);
            floor.addColorStop(0, '#1a0533');
            floor.addColorStop(1, '#07010f');
            ctx.fillStyle = floor;
            ctx.fillRect(0, horizon, W, H - horizon);

            ctx.save();
            ctx.shadowColor = '%%GRID_COLOR%%';
            ctx.shadowBlur = 8;
            ctx.lineWidth = 1.4;
            const depth = H - horizon;
            for (let i = -24; i <= 24; i++) {
                ctx.strokeStyle = `rgba(%%GRID_RGB%%, ${0.55 - Math.abs(i) * 0.012})`;
                ctx.beginPath();
                ctx.moveTo(cx + i * W * 0.012, horizon);
                ctx.lineTo(cx + i * W * 0.11, H);
                ctx.stroke();
            }
            const speed = (t * 0.012) % 1;
            for (let k = 0; k < 18; k++) {
                const z = (k + speed) / 18;
                const y = horizon + depth * z * z;
                ctx.strokeStyle = `rgba(%%GRID_RGB%%, ${0.12 + z * 0.6})`;
                ctx.beginPath(); ctx.moveTo(0, y); ctx.lineTo(W, y); ctx.stroke();
            }
            ctx.restore();

            // horizon glow line
            const glow = ctx.createLinearGradient(0, horizon - 2, 0, horizon + 2);
            glow.addColorStop(0, 'rgba(%%ACCENT_RGB%%, 0)');
            glow.addColorStop(0.5, 'rgba(%%ACCENT_RGB%%, 0.9)');
            glow.addColorStop(1, 'rgba(%%ACCENT_RGB%%, 0)');
            ctx.fillStyle = glow;
            ctx.fillRect(0, horizon - 2, W, 4);

            requestAnimationFrame(draw);
        }
        init();
        draw();
        window.addEventListener('resize', init);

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
        setTimeout(typeWriter, 650);
    })();
    </script>
</body>
</html>
