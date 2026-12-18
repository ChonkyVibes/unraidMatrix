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
        background: #000;
        color: %%ACCENT_COLOR%%;
        font-family: 'Courier New', Courier, monospace;
        margin: 0; padding: 0;
        display: flex; justify-content: center; align-items: center;
        height: 100vh; overflow: hidden;
    }
    #arcade-canvas { position: fixed; inset: 0; width: 100%; height: 100%; z-index: 0; pointer-events: none; image-rendering: pixelated; }
    .scanlines {
        position: fixed; inset: 0; pointer-events: none; z-index: 5;
        background: repeating-linear-gradient(to bottom, transparent 0, transparent 2px, rgba(0,0,0,0.22) 2px, rgba(0,0,0,0.22) 3px);
    }
    .vignette { position: fixed; inset: 0; pointer-events: none; z-index: 6; box-shadow: inset 0 0 160px rgba(0,0,0,0.9); }
    #login {
        position: relative; z-index: 10; width: 400px;
        background: rgba(0, 0, 0, 0.88);
        border: 4px solid %%ACCENT_COLOR%%;
        box-shadow: 0 0 0 4px #000, 0 0 0 6px rgba(%%ACCENT_RGB%%, 0.45), 0 0 34px rgba(%%ACCENT_RGB%%, 0.3);
        image-rendering: pixelated;
    }
    .arcade-header {
        display: flex; justify-content: space-between; align-items: center;
        padding: 0.45rem 0.9rem; font-size: 0.62rem; font-weight: bold; letter-spacing: 0.22em; text-transform: uppercase;
        color: #000; background: %%ACCENT_COLOR%%;
    }
    .login-body { padding: 1.6rem 1.8rem 1.4rem; display: flex; flex-direction: column; align-items: center; }
    .aliens-row { display: flex; gap: 14px; margin-bottom: 1rem; }
    .aliens-row canvas { width: 33px; height: 24px; image-rendering: pixelated; }
    h1 {
        font-size: 1.75rem; font-weight: 900; text-align: center; margin: 0 0 0.3rem; letter-spacing: 0.14em;
        color: %%ALIEN_COLOR%%; text-transform: uppercase;
        text-shadow: 3px 3px 0 rgba(%%ACCENT_RGB%%, 0.55), 0 0 16px rgba(%%ALIEN_RGB%%, 0.35);
    }
    .subtitle {
        font-size: 0.7rem; color: %%ACCENT_COLOR%%; letter-spacing: 0.26em; text-transform: uppercase;
        margin-bottom: 1.5rem; min-height: 1em; font-weight: bold;
    }
    .subtitle-cursor {
        display: inline-block; width: 8px; height: 0.85em; margin-left: 2px; vertical-align: middle;
        background: %%ACCENT_COLOR%%; animation: blink 1s step-end infinite;
    }
    @keyframes blink { 0%, 100% { opacity: 1; } 50% { opacity: 0; } }
    .field-label { font-size: 0.62rem; font-weight: bold; letter-spacing: 0.24em; color: rgba(%%ALIEN_RGB%%, 0.7); text-transform: uppercase; margin-bottom: 0.35rem; }
    .input-row {
        display: flex; align-items: center; margin-bottom: 1rem; padding: 0 0.75rem;
        background: #000; border: 2px solid rgba(%%ACCENT_RGB%%, 0.45);
        transition: border-color 0.15s, box-shadow 0.15s;
    }
    .input-row:focus-within { border-color: %%ACCENT_COLOR%%; box-shadow: 0 0 0 2px rgba(%%ACCENT_RGB%%, 0.25); }
    .input-prompt { color: %%ACCENT_COLOR%%; padding-right: 0.55rem; font-size: 0.75rem; user-select: none; }
    .input-row:focus-within .input-prompt { animation: blink 0.8s step-end infinite; }
    .input-row input {
        flex: 1; background: transparent; border: none; outline: none; padding: 0.62rem 0;
        color: %%ALIEN_COLOR%%; caret-color: %%ACCENT_COLOR%%; font-family: 'Courier New', monospace; font-size: 0.95rem; font-weight: bold;
    }
    .input-row input::placeholder { color: rgba(%%ALIEN_RGB%%, 0.25); font-weight: normal; }
    .btn-wrap { width: 100%; margin-top: 0.4rem; }
    .insert-coin {
        text-align: center; font-size: 0.66rem; font-weight: bold; letter-spacing: 0.3em; text-transform: uppercase;
        color: %%SAUCER_COLOR%%; margin-bottom: 0.6rem; animation: blink 1.2s step-end infinite;
    }
    .button, .button--small {
        display: block; width: 100%; padding: 0.72rem 1rem; cursor: pointer; text-align: center; text-decoration: none;
        background: %%ACCENT_COLOR%%; color: #000; border: none;
        box-shadow: 4px 4px 0 rgba(%%ACCENT_RGB%%, 0.35);
        font-family: 'Courier New', monospace; font-size: 0.82rem; font-weight: 900; letter-spacing: 0.32em; text-transform: uppercase;
        transition: transform 0.08s, box-shadow 0.08s, background 0.15s;
    }
    .button:hover, .button--small:hover { background: %%ALIEN_COLOR%%; }
    .button:active, .button--small:active { transform: translate(4px, 4px); box-shadow: none; }
    .error {
        color: %%SAUCER_COLOR%%; font-size: 0.78rem; font-weight: bold; margin-bottom: 0.75rem; padding: 0.5rem 0.75rem; text-align: center;
        background: rgba(%%SAUCER_RGB%%, 0.1); border: 2px solid rgba(%%SAUCER_RGB%%, 0.55);
    }
    .status-bar {
        display: flex; align-items: center; gap: 0.5rem; width: 100%; margin-top: 1.2rem; padding-top: 0.8rem;
        border-top: 2px dashed rgba(%%ACCENT_RGB%%, 0.25); font-size: 0.58rem; font-weight: bold; letter-spacing: 0.16em; text-transform: uppercase;
        color: rgba(%%ACCENT_RGB%%, 0.55);
    }
    .status-led { width: 7px; height: 7px; background: %%ACCENT_COLOR%%; animation: blink 2s step-end infinite; }
    .recovery { display: block; text-align: center; margin-top: 0.9rem; font-size: 0.66rem; color: rgba(%%ALIEN_RGB%%, 0.4); text-decoration: none; letter-spacing: 0.08em; }
    .recovery:hover { color: %%ACCENT_COLOR%%; }
    @media (max-width: 500px) { #login { width: 92%; } .login-body { padding: 1.4rem 1.2rem 1.2rem; } h1 { font-size: 1.35rem; } }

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
    <canvas id="arcade-canvas"></canvas>
    <div class="scanlines"></div>
    <div class="vignette"></div>

    <section id="login">
        <div class="arcade-header"><span>Arcade Attack</span><span>1UP</span></div>
        <div class="login-body">
            <div class="aliens-row"><canvas width="11" height="8" data-alien="0"></canvas><canvas width="11" height="8" data-alien="1"></canvas><canvas width="11" height="8" data-alien="2"></canvas></div>
            <h1>%%SERVER_NAME%%</h1>
            <div class="subtitle" id="subtitle"><span class="subtitle-cursor"></span></div>

            <div class="form">
                <form class="js-removeTimeout" action="/login" method="POST">
                    <? if (($twoFactorRequired && !empty($token)) || !$twoFactorRequired) { ?>

                        <? if ($error) echo "<div class='error'>$error</div>"; ?>

                        <div class="field-label">Username</div>
                        <div class="input-row">
                            <span class="input-prompt">&#9654;</span>
                            <input name="username" type="text" placeholder="<?=_('Username')?>" autocapitalize="none" autocomplete="off" spellcheck="false" autofocus required>
                        </div>

                        <div class="field-label">Password</div>
                        <div class="input-row">
                            <span class="input-prompt">&#9654;</span>
                            <input name="password" type="password" placeholder="<?=_('Password')?>" required>
                        </div>

                        <? if ($twoFactorRequired && !empty($token)) { ?>
                            <input name="token" type="hidden" value="<?= $token ?>">
                        <? } ?>

                        <div class="btn-wrap">
                            <div class="insert-coin">Insert coin</div>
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
                    <span>Player 1 &middot; Credit 01 &middot; Ready</span>
                </div>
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
        // Original pixel aliens (11x8), two animation frames each.
        const ALIENS = [
            [['.....#.....', '...#####...', '..#######..', '.##.###.##.', '.###.#.###.', '..#######..', '...#.#.#...', '..#.....#..'],
             ['.....#.....', '...#####...', '..#######..', '.##.###.##.', '.###.#.###.', '..#######..', '...#.#.#...', '...#...#...']],
            [['#.........#', '##.......##', '###.###.###', '###########', '.#########.', '..##.#.##..', '...#...#...', '..#.....#..'],
             ['...........', '#.........#', '###.###.###', '###########', '###########', '..##.#.##..', '...#...#...', '...#...#...']],
            [['.....#.....', '....###....', '..#######..', '.##.#.#.##.', '###########', '..#.#.#.#..', '.#.#...#.#.', '#.........#'],
             ['.....#.....', '....###....', '..#######..', '.##.#.#.##.', '###########', '.#.#.#.#.#.', '..#.....#..', '.#.......#.']],
        ];
        const CANNON = ['.....#.....', '....###....', '....###....', '.#########.', '###########', '###########'];
        const SAUCER = ['.....######.....', '...##########...', '..############..', '.##.##.##.##.##.', '################', '..###..##..###..', '...#........#...'];
        const BOOM = ['#...#.#...#', '.#.......#.', '..#.#.#.#..', '#.........#', '..#.#.#.#..', '.#.......#.', '#...#.#...#'];
        const ACCENT = '%%ACCENT_COLOR%%', ALIEN = '%%ALIEN_COLOR%%', SAUCER_C = '%%SAUCER_COLOR%%';

        // The little aliens above the server name, wiggling in time with the big ones.
        const minis = Array.from(document.querySelectorAll('.aliens-row canvas'));
        function drawSprite(c, rows, x, y, p, colour) {
            c.fillStyle = colour;
            for (let r = 0; r < rows.length; r++)
                for (let k = 0; k < rows[r].length; k++)
                    if (rows[r][k] === '#') c.fillRect(x + k * p, y + r * p, p, p);
        }
        function drawMinis(f) {
            minis.forEach(m => { const c = m.getContext('2d'); c.clearRect(0, 0, 11, 8); drawSprite(c, ALIENS[+m.dataset.alien][f], 0, 0, 1, ALIEN); });
        }

        const canvas = document.getElementById('arcade-canvas');
        const ctx = canvas.getContext('2d');
        const COLS = 11, ROWS = 5;
        let W, H, P, gap, aliens, fx, fy, dir, stepEvery, tick, animF, shots, bombs, booms, bunkers, cannon, saucer, score, hi = 0, wave = 0, hitFlash;

        function newWave() {
            wave++;
            aliens = [];
            for (let r = 0; r < ROWS; r++)
                for (let c = 0; c < COLS; c++) aliens.push({ r, c, type: r === 0 ? 0 : r < 3 ? 1 : 2, alive: true });
            fx = Math.max(P * 4, (W - COLS * gap) / 2 - P * 20); fy = P * 18;
            dir = 1; tick = 0; animF = 0;
            stepEvery = Math.max(6, 22 - wave * 2);
        }
        function makeBunkers() {
            bunkers = [];
            const n = W < 700 ? 2 : 4, bw = 22, bh = 14, y = H - P * 34;
            for (let b = 0; b < n; b++) {
                const x0 = Math.round((W / (n + 1)) * (b + 1) / P - bw / 2);
                for (let i = 0; i < bw; i++)
                    for (let j = 0; j < bh; j++) {
                        const arch = j > bh - 6 && i > 6 && i < bw - 7;          // doorway at the bottom
                        const corner = j + i < 4 || j + (bw - 1 - i) < 4;         // rounded top corners
                        if (!arch && !corner) bunkers.push({ x: (x0 + i) * P, y: y + j * P });
                    }
            }
        }
        function init() {
            W = canvas.width = window.innerWidth; H = canvas.height = window.innerHeight;
            P = Math.max(2, Math.min(5, Math.floor(Math.min(W / 300, H / 210))));
            gap = P * 16;
            shots = []; bombs = []; booms = []; saucer = null; hitFlash = 0;
            score = score || 0;
            cannon = { x: W / 2, target: W / 2, cool: 0 };
            newWave(); makeBunkers();
        }

        function alienBox(a) { return { x: fx + a.c * gap, y: fy + a.r * P * 13, w: P * 11, h: P * 8 }; }
        function hits(px, py, b) { return px >= b.x && px <= b.x + b.w && py >= b.y && py <= b.y + b.h; }
        function chipBunker(px, py, radius) {
            let hit = false;
            for (let i = bunkers.length - 1; i >= 0; i--) {
                const b = bunkers[i];
                if (Math.abs(b.x - px) <= radius && Math.abs(b.y - py) <= radius) { bunkers.splice(i, 1); hit = true; }
            }
            return hit;
        }

        function step() {
            tick++;
            const live = aliens.filter(a => a.alive);
            if (!live.length) { newWave(); if (wave % 3 === 1) makeBunkers(); return; }

            // March: sideways in steps, down a row at the edges, faster as their numbers drop.
            const every = Math.max(2, Math.round(stepEvery * (0.35 + 0.65 * live.length / (ROWS * COLS))));
            if (tick % every === 0) {
                animF ^= 1; drawMinis(animF);
                const xs = live.map(a => fx + a.c * gap);
                const minX = Math.min(...xs), maxX = Math.max(...xs) + P * 11;
                if ((dir > 0 && maxX + P * 3 > W - P * 4) || (dir < 0 && minX - P * 3 < P * 4)) { dir = -dir; fy += P * 6; }
                else fx += dir * P * 3;
                // Too low: they "land", the screen clears and a new wave starts.
                if (fy + ROWS * P * 13 > H - P * 40) { booms.push(...live.map(a => ({ ...alienBox(a), t: 14 }))); newWave(); makeBunkers(); return; }
            }

            // The cannon slides under a random column and fires.
            if (Math.abs(cannon.target - cannon.x) < P) {
                const pick = live[Math.floor(Math.random() * live.length)];
                cannon.target = Math.max(P * 8, Math.min(W - P * 8, fx + pick.c * gap + P * 5.5));
            }
            cannon.x += Math.sign(cannon.target - cannon.x) * Math.min(P * 1.2, Math.abs(cannon.target - cannon.x));
            if (--cannon.cool <= 0 && shots.length < 1 && !hitFlash) { shots.push({ x: cannon.x, y: H - P * 16 }); cannon.cool = 18; }

            // Bottom alien of a random column drops a bomb now and then.
            if (Math.random() < 0.035 && bombs.length < 3) {
                const col = live[Math.floor(Math.random() * live.length)].c;
                const low = live.filter(a => a.c === col).sort((a, b) => b.r - a.r)[0], bx = alienBox(low);
                bombs.push({ x: bx.x + bx.w / 2, y: bx.y + bx.h, z: 0 });
            }

            // Mystery saucer.
            if (!saucer && Math.random() < 0.002) saucer = { x: Math.random() < 0.5 ? -P * 16 : W, y: P * 8, v: 0 };
            if (saucer) {
                if (!saucer.v) saucer.v = saucer.x < 0 ? P * 0.8 : -P * 0.8;
                saucer.x += saucer.v;
                if (saucer.x < -P * 20 || saucer.x > W + P * 4) saucer = null;
            }

            for (let i = shots.length - 1; i >= 0; i--) {
                const s = shots[i]; s.y -= P * 3;
                let gone = s.y < 0 || chipBunker(s.x, s.y, P);
                if (!gone && saucer && hits(s.x, s.y, { x: saucer.x, y: saucer.y, w: P * 16, h: P * 7 })) {
                    booms.push({ x: saucer.x + P * 2, y: saucer.y, w: P * 11, h: P * 7, t: 24, colour: SAUCER_C, pts: [50, 100, 150, 300][Math.floor(Math.random() * 4)] });
                    score += booms[booms.length - 1].pts; saucer = null; gone = true;
                }
                if (!gone) for (const a of live) {
                    const b = alienBox(a);
                    if (hits(s.x, s.y, b)) { a.alive = false; booms.push({ ...b, t: 10 }); score += [30, 20, 10][a.type]; gone = true; break; }
                }
                if (gone) shots.splice(i, 1);
            }
            for (let i = bombs.length - 1; i >= 0; i--) {
                const b = bombs[i]; b.y += P * 1.4; b.z++;
                let gone = b.y > H - P * 6 || chipBunker(b.x, b.y, P * 2);
                if (!gone && !hitFlash && Math.abs(b.x - cannon.x) < P * 5.5 && b.y > H - P * 14) { hitFlash = 60; gone = true; }
                if (gone) bombs.splice(i, 1);
            }
            if (hitFlash && --hitFlash === 0) cannon.x = cannon.target = W / 2;
            booms = booms.filter(b => --b.t > 0);
            hi = Math.max(hi, score);
        }

        function text(s, x, y, colour, align) {
            ctx.fillStyle = colour; ctx.textAlign = align || 'left';
            ctx.fillText(s, x, y);
        }
        function draw() {
            step();
            ctx.fillStyle = '#000';
            ctx.fillRect(0, 0, W, H);

            ctx.font = `bold ${P * 5}px "Courier New", monospace`;
            ctx.textBaseline = 'top';
            text('SCORE ' + String(score).padStart(5, '0'), P * 6, P * 2, ALIEN);
            text('HI ' + String(hi).padStart(5, '0'), W - P * 6, P * 2, ALIEN, 'right');
            text('WAVE ' + wave, W / 2, P * 2, ACCENT, 'center');

            for (const a of aliens) if (a.alive) { const b = alienBox(a); drawSprite(ctx, ALIENS[a.type][animF], b.x, b.y, P, ALIEN); }
            for (const b of booms) {
                if (b.pts) text(String(b.pts), b.x + b.w / 2, b.y, b.colour, 'center');
                else drawSprite(ctx, BOOM, b.x, b.y, P, b.colour || ALIEN);
            }
            if (saucer) drawSprite(ctx, SAUCER, saucer.x, saucer.y, P, SAUCER_C);

            ctx.fillStyle = ACCENT;
            for (const b of bunkers) ctx.fillRect(b.x, b.y, P, P);
            for (const s of shots) ctx.fillRect(s.x - P / 2, s.y, P, P * 4);
            ctx.fillStyle = ALIEN;
            for (const b of bombs) {                                   // zig-zag bombs
                const o = (b.z >> 2) % 2 ? P : -P;
                ctx.fillRect(b.x - P / 2 + o, b.y, P, P * 2); ctx.fillRect(b.x - P / 2 - o, b.y + P * 2, P, P * 2);
            }
            if (!hitFlash) drawSprite(ctx, CANNON, cannon.x - P * 5.5, H - P * 13, P, ACCENT);
            else if ((hitFlash >> 2) % 2) drawSprite(ctx, BOOM, cannon.x - P * 5.5, H - P * 13, P, ACCENT);

            ctx.fillStyle = ACCENT;
            ctx.fillRect(0, H - P * 5, W, P);
            requestAnimationFrame(draw);
        }
        drawMinis(0);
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
