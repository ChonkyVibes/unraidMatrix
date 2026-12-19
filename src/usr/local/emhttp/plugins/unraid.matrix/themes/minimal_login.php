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
        background: #0b0d10;
        color: #e8ebf0;
        font-family: clear-sans, -apple-system, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
        margin: 0; padding: 0;
        display: flex; justify-content: center; align-items: center;
        height: 100vh; overflow: hidden;
    }
    #blob-canvas { position: fixed; inset: 0; width: 100%; height: 100%; z-index: 0; pointer-events: none; }
    .grain {
        position: fixed; inset: 0; pointer-events: none; z-index: 2; opacity: 0.35;
        background-image: radial-gradient(rgba(255,255,255,0.035) 1px, transparent 1px);
        background-size: 3px 3px;
    }
    #login {
        position: relative; z-index: 10; width: 360px;
        padding: 2.1rem 2rem 1.6rem;
        background: rgba(20, 23, 28, 0.72);
        border: 1px solid rgba(255, 255, 255, 0.08);
        border-radius: 18px;
        backdrop-filter: blur(20px) saturate(140%); -webkit-backdrop-filter: blur(20px) saturate(140%);
        box-shadow: 0 24px 70px rgba(0, 0, 0, 0.5), inset 0 1px 0 rgba(255, 255, 255, 0.05);
        display: flex; flex-direction: column; align-items: center;
    }
    .mark {
        width: 40px; height: 40px; border-radius: 12px; margin-bottom: 1rem;
        background: linear-gradient(135deg, %%ACCENT_COLOR%%, rgba(%%ACCENT_RGB%%, 0.35));
        box-shadow: 0 8px 24px rgba(%%ACCENT_RGB%%, 0.35);
    }
    h1 { margin: 0 0 0.3rem; font-size: 1.45rem; font-weight: 600; letter-spacing: -0.01em; color: #f4f6f9; text-align: center; }
    .subtitle { font-size: 0.85rem; color: #8b93a1; margin-bottom: 1.7rem; min-height: 1.2em; text-align: center; }
    .subtitle-cursor { display: inline-block; width: 1.5px; height: 1em; margin-left: 2px; vertical-align: text-bottom; background: %%ACCENT_COLOR%%; animation: blink 1.1s step-end infinite; }
    @keyframes blink { 0%, 100% { opacity: 1; } 50% { opacity: 0; } }
    .field-label { font-size: 0.75rem; font-weight: 500; color: #9aa3b2; margin-bottom: 0.4rem; }
    .input-row {
        display: flex; align-items: center; margin-bottom: 1rem; padding: 0 0.85rem;
        background: rgba(255, 255, 255, 0.04); border: 1px solid rgba(255, 255, 255, 0.1); border-radius: 10px;
        transition: border-color 0.15s, box-shadow 0.15s, background 0.15s;
    }
    .input-row:focus-within { border-color: %%ACCENT_COLOR%%; background: rgba(255, 255, 255, 0.06); box-shadow: 0 0 0 4px rgba(%%ACCENT_RGB%%, 0.18); }
    .input-prompt { display: none; }
    .input-row input {
        flex: 1; background: transparent; border: none; outline: none; padding: 0.72rem 0;
        color: #f4f6f9; caret-color: %%ACCENT_COLOR%%; font-family: inherit; font-size: 0.95rem;
    }
    .input-row input::placeholder { color: #5d6573; }
    .btn-wrap { width: 100%; margin-top: 0.5rem; }
    .button, .button--small {
        display: block; width: 100%; padding: 0.78rem 1rem; cursor: pointer; text-align: center; text-decoration: none;
        border: none; border-radius: 10px; background: %%ACCENT_COLOR%%; color: #0b0d10;
        font-family: inherit; font-size: 0.92rem; font-weight: 600;
        transition: filter 0.15s, transform 0.15s, box-shadow 0.15s;
        box-shadow: 0 6px 18px rgba(%%ACCENT_RGB%%, 0.25);
    }
    .button:hover, .button--small:hover { filter: brightness(1.08); transform: translateY(-1px); box-shadow: 0 10px 26px rgba(%%ACCENT_RGB%%, 0.35); }
    .error {
        color: #ffb4b4; font-size: 0.82rem; margin-bottom: 0.85rem; padding: 0.6rem 0.8rem; text-align: center;
        background: rgba(255, 90, 90, 0.1); border: 1px solid rgba(255, 90, 90, 0.28); border-radius: 10px;
    }
    .status-bar {
        display: flex; align-items: center; justify-content: center; gap: 0.45rem; width: 100%; margin-top: 1.3rem;
        font-size: 0.72rem; color: #6f7786;
    }
    .status-led { width: 6px; height: 6px; border-radius: 50%; background: %%ACCENT_COLOR%%; }
    .recovery { display: block; text-align: center; margin-top: 0.7rem; font-size: 0.75rem; color: #7d8696; text-decoration: none; }
    .recovery:hover { color: #e8ebf0; }
    @media (max-width: 500px) { #login { width: 92%; padding: 1.7rem 1.3rem 1.3rem; } }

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
    <canvas id="blob-canvas"></canvas>
    <div class="grain"></div>

    <section id="login">
            <div class="mark"></div>
            <h1>%%SERVER_NAME%%</h1>
            <div class="subtitle" id="subtitle"><span class="subtitle-cursor"></span></div>

            <div class="form">
                <form class="js-removeTimeout" action="/login" method="POST">
                    <? if (($twoFactorRequired && !empty($token)) || !$twoFactorRequired) { ?>

                        <? if ($error) echo "<div class='error'>$error</div>"; ?>

                        <div class="field-label">Username</div>
                        <div class="input-row">
                            <span class="input-prompt"></span>
                            <input name="username" type="text" placeholder="<?=_('Username')?>" autocapitalize="none" autocomplete="off" spellcheck="false" autofocus required>
                        </div>

                        <div class="field-label">Password</div>
                        <div class="input-row">
                            <span class="input-prompt"></span>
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
                    <span>Secure connection</span>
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
        const canvas = document.getElementById('blob-canvas');
        const ctx = canvas.getContext('2d');
        let W, H;
        const blobs = [
            { x: 0.28, y: 0.32, r: 0.42, a: 0.30, sx: 0.00021, sy: 0.00017, p: 0.0 },
            { x: 0.74, y: 0.70, r: 0.38, a: 0.20, sx: 0.00016, sy: 0.00023, p: 2.1 },
            { x: 0.62, y: 0.22, r: 0.26, a: 0.10, sx: 0.00027, sy: 0.00013, p: 4.2, white: true },
        ];
        function init() { W = canvas.width = window.innerWidth; H = canvas.height = window.innerHeight; }
        let t = 0;
        function draw() {
            t += 16;
            ctx.fillStyle = '#0b0d10';
            ctx.fillRect(0, 0, W, H);
            const m = Math.max(W, H);
            for (const b of blobs) {
                const x = (b.x + Math.sin(t * b.sx + b.p) * 0.08) * W;
                const y = (b.y + Math.cos(t * b.sy + b.p) * 0.08) * H;
                const g = ctx.createRadialGradient(x, y, 0, x, y, b.r * m);
                const c = b.white ? '255,255,255' : '%%ACCENT_RGB%%';
                g.addColorStop(0, `rgba(${c}, ${b.a})`);
                g.addColorStop(1, `rgba(${c}, 0)`);
                ctx.fillStyle = g;
                ctx.fillRect(0, 0, W, H);
            }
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
