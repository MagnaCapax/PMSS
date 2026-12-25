<?php
/** Account-side UI opener. This file is self-contained for the customer PHP tree. */
const PMSS_PIKKUMIES_UI_TOKEN_DIR = '/.config/pmss/ui/tokens/'; // Reserved for port C.

/** Render one fixed launcher state without exposing a token or account path. */
function pmssPikkumiesOpenPage($state, $started)
{
    $pages = [
        'ready' => ['Getting Pikkumies ready.', 'The first time can take several minutes. This page updates by itself.'],
        'setup' => ['Pikkumies needs a one-time setup.', 'It takes a few minutes and happens once.'],
        'setting-up' => ['Setting up Pikkumies.', 'This happens once. You can leave this page.'],
        'memory' => ['Not enough memory for Pikkumies.', 'Your account has less memory than the about 1 GB it needs.'],
        'moving' => ['Your account is being moved to a new server.', 'Pikkumies returns when the move finishes.'],
        'error' => ['Pikkumies cannot open for this account yet.', 'Please contact support.'],
        'cross-site' => ['Open Pikkumies from your control panel.', ''],
        'old-browser' => ['Your browser is too old for Pikkumies. Please update it.', ''],
        'not-running' => ['Pikkumies is not running right now.', 'Open it again from your control panel.'],
    ];
    $copy = $pages[$state] ?? $pages['error'];
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $ui = ($_GET['ui'] ?? '') === 'hermes' ? 'hermes' : 'simplified';
    $retry = 'pikkumiesOpen.php?ui='.$ui.'&started='.(int) $started;
    if ($state === 'ready' || $state === 'setting-up') header('Refresh: 5; url='.$retry);
    if ($state === 'cross-site' || $state === 'old-browser') http_response_code(403);
    $slow = $started > 0 && time() - $started > ($state === 'ready' ? 900 : 180)
        ? ' Taking longer than usual. Contact support.' : '';
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<title>Pikkumies</title><style>html{color-scheme:dark}body{background:#0f1720;color:#f9fafb;font:14px system-ui;margin:0;padding:16px}'
        .'main{max-width:480px;margin:10vh auto;padding:24px;border:1px solid #374151;border-radius:12px}'
        .'h1{font-size:18px}a{color:#93c5fd}</style><main><h1>'.htmlspecialchars($copy[0], ENT_QUOTES, 'UTF-8').'</h1>';
    if ($copy[1] !== '' || $slow !== '') echo '<p>'.htmlspecialchars($copy[1].$slow, ENT_QUOTES, 'UTF-8').'</p>';
    if ($state === 'cross-site') echo '<p><a href="index.php">Open your control panel</a></p>';
    if ($state === 'setup') echo '<p><a href="pikkumiesOpen.php?ui='.$ui.'&amp;view=setup">Set up now</a></p>';
    if ($state === 'memory') echo '<p><a href="mailto:support@pulsedmedia.com">Contact support</a></p>';
    if ($state === 'not-running') echo '<p><button onclick="location.href=\'pikkumiesOpen.php?session=pm1\'">Reconnect</button></p>';
    if ($state === 'error') echo '<p><a href="mailto:support@pulsedmedia.com">Contact support</a></p>';
    echo '</main></html>';
}

/** Read the production v1 memory ceiling, including parent slice limits. */
function pmssPikkumiesOpenMemoryLow($cgroupFile = '/proc/self/cgroup', $root = '/sys/fs/cgroup/memory')
{
    $rows = @file($cgroupFile, FILE_IGNORE_NEW_LINES);
    if (!is_array($rows)) return false;
    foreach ($rows as $row) {
        $parts = explode(':', $row, 3);
        if (count($parts) !== 3 || !in_array('memory', explode(',', $parts[1]), true)) continue;
        $relative = '/'.ltrim($parts[2], '/');
        do {
            foreach (['memory.limit_in_bytes', 'memory.soft_limit_in_bytes'] as $file) {
                $path = rtrim($root, '/').$relative.'/'.$file;
                $raw = @file_get_contents($path, false, null, 0, 32);
                if (is_string($raw) && preg_match('/^[1-9][0-9]*\s*$/D', $raw)
                    && (int) $raw < 400 * 1048576) return true;
            }
            if ($relative === '/') break;
            $relative = dirname($relative);
        } while ($relative !== '.');
    }
    return false;
}

/** Status never starts the UI or mints a bearer token. */
function pmssPikkumiesOpenStatusEmit($visible, $ready, $origin = '', $setup = false)
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(array('visible' => (bool) $visible, 'ready' => (bool) $ready,
        'setup' => (bool) $setup,
        'origin' => $visible ? $origin : ''));
}

/** An account-local socket is live only when it accepts a connection. */
function pmssPikkumiesOpenSocketLive($socket, $timeout = 0.3)
{
    if (!is_file($socket) && !file_exists($socket)) return false;
    $stream = @stream_socket_client('unix://'.$socket, $errno, $error, $timeout);
    if (!is_resource($stream)) return false;
    fclose($stream);
    return true;
}

/** A live account transfer hold keeps the launcher out of the copied state. */
function pmssPikkumiesOpenMoving($local)
{
    $path = $local.'/eternals.hold';
    if (!is_file($path) || is_link($path)) return false;
    $data = json_decode((string) @file_get_contents($path, false, null, 0, 64), true);
    return is_array($data) && isset($data['until']) && is_int($data['until'])
        && $data['until'] > time();
}

/** Delete expired launch tokens, then publish at most one new 0600 token. */
function pmssPikkumiesOpenTokenMint($directory)
{
    if (is_link($directory) || (!is_dir($directory) && !@mkdir($directory, 0700, true))) return '';
    @chmod($directory, 0700);
    $live = [];
    foreach (glob($directory.'/*') ?: [] as $path) {
        if (preg_match('/^[0-9a-f]{64}$/D', basename($path)) !== 1 || is_link($path)) continue;
        if (!is_file($path) || time() - (int) @filemtime($path) >= 60) {
            @unlink($path);
            continue;
        }
        $live[] = $path;
    }
    if (count($live) >= 8) return '';
    $token = bin2hex(random_bytes(32));
    $path = $directory.'/'.$token;
    $file = @fopen($path, 'x');
    if (!is_resource($file)) return '';
    $ok = @chmod($path, 0600) && @fwrite($file, $token."\n") === 65 && @fflush($file);
    fclose($file);
    if (!$ok) { @unlink($path); return ''; }
    return $token;
}

/** Run one account Pikkumies verb detached, once at a time (flock on $lock), appending its output to $log. */
function pmssPikkumiesOpenBackground($binary, $verb, $lock, $log)
{
    if (!is_dir(dirname($lock))) @mkdir(dirname($lock), 0700, true);
    // setsid: a process left in php-cgi's group dies when php-cgi recycles (live QA 2026-10-21).
    // PIKKUMIES_ATTENDED=1: a person clicked, so post-update builds as `pikkumies install` would (Pikkumies ADR-0013 addendum 2026-11-14).
    exec('umask 077 && PIKKUMIES_ATTENDED=1 /usr/bin/setsid flock -n -o '.escapeshellarg($lock).' nohup '.escapeshellarg($binary).' '.$verb
        .' </dev/null >>'.escapeshellarg($log).' 2>&1 &');
}

/** Record the four launch inputs, including the target of the published binary link. */
function pmssPikkumiesOpenLaunchConfig($origin, $panelOrigin, $launcherUrl, $link = '/opt/pikkumies-agentboard/agentboard')
{
    clearstatcache(true, $link);
    $version = @readlink($link);
    return is_string($version) ? json_encode(array('origin' => $origin, 'frameAncestor' => $panelOrigin,
        'launcherUrl' => $launcherUrl, 'agentboard' => $version))."\n" : false;
}

/** Serialize replacement and start; only a live socket with matching launch inputs is reused. */
function pmssPikkumiesOpenStart($binary, $local, $socket, $origin, $panelOrigin, $launcherUrl)
{
    $ui = $local.'/ui';
    if (is_link($ui) || (!is_dir($ui) && !@mkdir($ui, 0700, true))) return false;
    @chmod($ui, 0700);
    $record = $ui.'/launch-config.json';
    if (is_link($record) || is_link($ui.'/launch.lock')) return false;
    $lock = @fopen($ui.'/launch.lock', 'c');
    if (!is_resource($lock)) return false;
    @chmod($ui.'/launch.lock', 0600);
    try {
        for ($attempt = 0; !flock($lock, LOCK_EX | LOCK_NB); ++$attempt) {
            if ($attempt >= 50) return false;
            usleep(100000);
        }
        $config = pmssPikkumiesOpenLaunchConfig($origin, $panelOrigin, $launcherUrl);
        if ($config === false) return false;
        if (pmssPikkumiesOpenSocketLive($socket)) {
            if (is_file($record) && (fileperms($record) & 0777) === 0600
                && @file_get_contents($record) === $config) return true;
            // Use the account's existing PID and command-line checked stop path.
            $runner = dirname(dirname(dirname($local))).'/bin/pikkumiesHermesUi.php';
            if (!is_file($runner) || is_link($runner)) return false;
            exec('/usr/bin/php '.escapeshellarg($runner).' stop-simplified >/dev/null 2>&1', $unused, $rc);
            if ($rc !== 0) return false;
            $deadline = microtime(true) + 3;
            do {
                $remaining = max(0.001, $deadline - microtime(true));
                $live = pmssPikkumiesOpenSocketLive($socket, min(0.3, $remaining));
                if (!$live) break;
                usleep((int) (min(0.1, max(0, $deadline - microtime(true))) * 1000000));
            } while (microtime(true) < $deadline);
            if ($live) return false;
        }
        if (is_link($socket)) return false;
        @unlink($socket);
        $command = 'AGENTBOARD_LAUNCHER_URL='.escapeshellarg($launcherUrl)
            .' AGENTBOARD_ALLOWED_ORIGIN='.escapeshellarg($origin)
            .' AGENTBOARD_FRAME_ANCESTORS='.escapeshellarg($panelOrigin)
            .' '.escapeshellarg($binary).' ui start >>'.escapeshellarg($ui.'/launcher.log').' 2>&1';
        exec($command, $output, $rc);
        if ($rc !== 0) return false;
        for ($i = 0; $i < 30; $i++) {
            if (pmssPikkumiesOpenSocketLive($socket)) {
                $temp = @tempnam($ui, '.launch-config-');
                if ($temp === false) return false;
                $ok = @chmod($temp, 0600) && @file_put_contents($temp, $config) === strlen($config)
                    && @rename($temp, $record);
                if (!$ok) @unlink($temp);
                return $ok;
            }
            usleep(100000);
        }
        return false;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** Account-owned standard Agentboard has its own socket, tokens, and data. */
function pmssHermesAgentboardGateProbe($socket)
{
    $stream = @stream_socket_client('unix://'.$socket, $errno, $error, 1);
    if (!is_resource($stream)) return false;
    stream_set_timeout($stream, 1);
    fwrite($stream, "GET /api/sessions HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
    $status = fgets($stream, 256);
    fclose($stream);
    return is_string($status) && preg_match('/^HTTP\/1\.[01] 401(?: |$)/', trim($status)) === 1;
}

/** Resolve one published version for both executable and frontend paths. */
function pmssHermesAgentboardVersionPaths($link)
{
    $binary = realpath($link);
    if (!is_string($binary)) return false;
    $staticDir = dirname($binary).'/dist/client';
    if (!is_file($binary) || !is_executable($binary) || !is_file($staticDir.'/index.html')) return false;
    return [$binary, $staticDir];
}

function pmssHermesAgentboardStart($home, $origin, $panelOrigin, $launcherUrl)
{
    $paths = pmssHermesAgentboardVersionPaths('/opt/pikkumies-agentboard/agentboard');
    if ($paths === false) return false;
    [$binary, $staticDir] = $paths;
    $base = $home.'/.config/pmss/ui';
    $socket = $base.'/agentboard.sock';
    foreach ([$base, $base.'/tokens', $base.'/data', $base.'/tmp', $base.'/tmux'] as $dir) {
        if (is_link($dir) || (!is_dir($dir) && !@mkdir($dir, 0700, true))) return false;
        @chmod($dir, 0700);
    }
    if (!is_link($socket) && @fileowner($socket) === posix_geteuid()
        && pmssPikkumiesOpenSocketLive($socket)) {
        if (pmssHermesAgentboardGateProbe($socket)) return true;
        pmssHermesAgentboardStop($home);
        return false;
    }
    @unlink($socket);
    $env = 'HOME='.escapeshellarg($home).' TMPDIR='.escapeshellarg($base.'/tmp')
        .' TMUX_TMPDIR='.escapeshellarg($base.'/tmux')
        .' AGENTBOARD_MODE=standard AGENTBOARD_SOCKET='.escapeshellarg($socket)
        .' AGENTBOARD_TOKEN_DIR='.escapeshellarg($base.'/tokens')
        .' AGENTBOARD_DATA_DIR='.escapeshellarg($base.'/data')
        .' AGENTBOARD_STATIC_DIR='.escapeshellarg($staticDir)
        .' AGENTBOARD_ALLOWED_ORIGIN='.escapeshellarg($origin)
        .' AGENTBOARD_FRAME_ANCESTORS='.escapeshellarg($panelOrigin)
        .' AGENTBOARD_LAUNCHER_URL='.escapeshellarg($launcherUrl);
    $command = $env.' /usr/bin/setsid nohup '.escapeshellarg($binary).' </dev/null >>'.escapeshellarg($base.'/agentboard.log').' 2>&1 & echo $!';
    $rows = []; exec($command, $rows, $rc);
    $pid = trim((string) ($rows[0] ?? ''));
    if ($rc !== 0 || !preg_match('/^[1-9][0-9]*$/D', $pid)) return false;
    @file_put_contents($base.'/agentboard.pid', $pid."\n");
    for ($i = 0; $i < 30; ++$i) {
        if (!is_link($socket) && @fileowner($socket) === posix_geteuid()
            && pmssHermesAgentboardGateProbe($socket)) return true;
        usleep(100000);
    }
    pmssHermesAgentboardStop($home);
    return false;
}

/** Never signal a PID unless it is the account's pinned Agentboard process. */
function pmssHermesAgentboardStop($home)
{
    $pidFile = $home.'/.config/pmss/ui/agentboard.pid';
    clearstatcache(true, $pidFile);
    $pid = is_file($pidFile) && !is_link($pidFile) ? trim((string) @file_get_contents($pidFile)) : '';
    if (!preg_match('/^[1-9][0-9]*$/D', $pid)) return;
    $proc = '/proc/'.$pid;
    $cmd = @file_get_contents($proc.'/cmdline');
    $arguments = is_string($cmd) ? explode("\0", $cmd) : [];
    foreach ($arguments as $argument) {
        if (@fileowner($proc) === posix_geteuid()
            && ($argument === '/opt/pikkumies-agentboard/agentboard'
                || preg_match('~\A/opt/pikkumies-agentboard/[A-Za-z0-9._-]+/agentboard\z~D', $argument) === 1)) {
            @posix_kill((int) $pid, defined('SIGTERM') ? SIGTERM : 15);
            return;
        }
    }
}

/** Hand one Welcome-bar question to Primary through `pikkumies ask`; returns its exit code, 1 when refused here. */
function pmssPikkumiesOpenAsk($binary, $local, $body)
{
    $request = json_decode((string) $body, true);
    $text = is_array($request) && is_string($request['text'] ?? null) ? $request['text'] : '';
    $nonce = is_array($request) && is_string($request['nonce'] ?? null) ? $request['nonce'] : '';
    if (trim($text) === '' || strlen($text) > 16000 || preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $nonce) !== 1) return 1;
    if (!is_file($binary) || !is_executable($binary) || !is_dir($local) || is_file($local.'/eternals.off')
        || pmssPikkumiesOpenMoving($local)) return 1;
    // The text goes on stdin only, never on a command line.
    $process = @proc_open('/usr/bin/timeout --kill-after=1s 10s '.escapeshellarg($binary).' ask '.escapeshellarg('--nonce='.$nonce),
        [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    if (!is_resource($process)) return 1;
    fwrite($pipes[0], $text);
    fclose($pipes[0]);
    $code = proc_close($process);
    return $code >= 0 && $code <= 6 ? $code : 1;
}

/** Older browsers may omit Fetch Site; require the panel's exact Referer origin. */
function pmssPikkumiesOpenSameOriginReferer($referer, $scheme, $authority)
{
    if (!is_string($referer) || !is_string($authority) || $referer === '' || $authority === '') return false;
    $source = parse_url($referer);
    $panel = parse_url($scheme.'://'.$authority);
    return is_array($source) && is_array($panel) && !isset($source['user']) && !isset($source['pass'])
        && strtolower($source['scheme'] ?? '') === strtolower($panel['scheme'] ?? '')
        && strtolower($source['host'] ?? '') === strtolower($panel['host'] ?? '')
        && ($source['port'] ?? ($scheme === 'https' ? 443 : 80)) === ($panel['port'] ?? ($scheme === 'https' ? 443 : 80));
}

// Derive identity from the PHP process, never from a request parameter.
$uid = function_exists('posix_geteuid') ? posix_geteuid() : -1;
$account = $uid >= 0 && function_exists('posix_getpwuid') ? posix_getpwuid($uid) : false;
$home = is_array($account) ? (string) ($account['dir'] ?? '') : '';
$name = is_array($account) ? (string) ($account['name'] ?? '') : '';
$panelScheme = ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'http' ? 'http' : 'https';
$sameOrigin = ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'same-origin'
    || ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'none'
    || (!isset($_SERVER['HTTP_SEC_FETCH_SITE']) && pmssPikkumiesOpenSameOriginReferer(
        $_SERVER['HTTP_REFERER'] ?? '', $panelScheme, $_SERVER['HTTP_HOST'] ?? ''));
$statusView = ($_GET['view'] ?? '') === 'status';
if (($_GET['view'] ?? '') === 'ask') {
    // A same-origin JSON POST from the panel page; a navigation (Fetch Site none) or a form post never reaches ask.
    $allowed = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $sameOrigin && $home !== ''
        && ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') !== 'none'
        && stripos((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') === 0;
    $code = $allowed ? pmssPikkumiesOpenAsk($home.'/.mcxPikkumies/pikkumies/bin/pikkumies',
        $home.'/.mcxPikkumies/pikkumies/local', file_get_contents('php://input', false, null, 0, 32768)) : 1;
    if (!$allowed) http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(array('accepted' => $code === 0, 'code' => $code));
    return;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || !$sameOrigin) {
    pmssPikkumiesOpenPage(!isset($_SERVER['HTTP_SEC_FETCH_SITE'])
        && ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '') === 'iframe' ? 'old-browser' : 'cross-site', 0);
    return;
}
if (($_GET['view'] ?? '') === 'not-running') {
    pmssPikkumiesOpenPage('not-running', 0);
    return;
}

$ui = $_GET['ui'] ?? 'simplified';
if ($ui === 'agentboard-pikkumies') {
    if (!$statusView && $home !== '') {
        $installer = $home.'/bin/install-hermes';
        if (is_file($installer) && !is_link($installer) && is_executable($installer))
            exec(escapeshellarg($installer).' stop >/dev/null 2>&1');
    }
    $ui = 'simplified';
}
if (!is_string($ui) || !in_array($ui, ['simplified', 'hermes', 'vanilla-hermes-web', 'vanilla-agentboard'], true)) {
    pmssPikkumiesOpenPage('error', 0);
    return;
}
if ($ui === 'vanilla-hermes-web' || $ui === 'vanilla-agentboard') {
    $install = $home.'/.hermes/pmss-install.status';
    $choice = $home.'/.config/pmss/ui/hermes-interface';
    $chosen = is_file($choice) && !is_link($choice) ? trim((string) @file_get_contents($choice)) : 'vanilla-hermes-web';
    // Old Agentboard selections converge to the native dashboard; port C is retired (ADR 0150).
    if ($chosen === 'vanilla-agentboard') $chosen = 'vanilla-hermes-web';
    $ui = 'vanilla-hermes-web';
    if ($home === '' || !preg_match('/^[a-z][a-z0-9]{0,7}$/D', $name)
        || is_link($install) || trim((string) @file_get_contents($install)) !== 'ready' || $chosen !== $ui) {
        if ($statusView) { pmssPikkumiesOpenStatusEmit(false, false); return; }
        pmssPikkumiesOpenPage('error', 0);
        return;
    }
    $host = strtolower(trim((string) @shell_exec('/bin/hostname -f')));
    if (preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/D', $host) !== 1) {
        pmssPikkumiesOpenPage('error', 0); return;
    }
    $panelOrigin = 'https://'.$host;
    $origin = $panelOrigin.'/user-'.$name.'/hermes/';
    $started = isset($_GET['started']) && ctype_digit((string) $_GET['started']) ? (int) $_GET['started'] : time();
    if ($statusView) { pmssPikkumiesOpenStatusEmit(true, true, $origin); return; }
    $installer = $home.'/bin/install-hermes';
    if (!is_file($installer) || is_link($installer) || !is_executable($installer)) {
        pmssPikkumiesOpenPage('error', $started); return;
    }
    exec(escapeshellarg($installer).' reconcile-key >/dev/null 2>&1', $keyLines, $keyRc);
    if ($keyRc !== 0) { pmssPikkumiesOpenPage('error', $started); return; }
    pmssHermesAgentboardStop($home);
    exec(escapeshellarg($installer).' start >/dev/null 2>&1', $lines, $rc);
    if ($rc !== 0) { pmssPikkumiesOpenPage('error', $started); return; }
    // Single-use sign-in; only the browser fragment carries the token.
    $token = pmssPikkumiesOpenTokenMint($home.'/.hermes/login-tokens');
    header('Cache-Control: no-store');
    header('Location: '.$panelOrigin.'/user-'.$name.'/hermesLogin.php'.($token !== '' ? '#token='.$token : ''), true, 302);
    return;
}
if (($ui !== 'simplified' && $ui !== 'hermes') || $home === '' || $name === '') {
    if ($statusView) { pmssPikkumiesOpenStatusEmit(false, false); return; }
    pmssPikkumiesOpenPage('error', 0);
    return;
}
$binary = $home.'/.mcxPikkumies/pikkumies/bin/pikkumies';
$local = $home.'/.mcxPikkumies/pikkumies/local';
if (!is_file($binary) || !is_executable($binary)
    || is_file($local.'/eternals.off') || !is_dir($local)) {
    if ($statusView) { pmssPikkumiesOpenStatusEmit(false, false); return; }
    pmssPikkumiesOpenPage('error', 0);
    return;
}
$host = strtolower(trim((string) @shell_exec('/bin/hostname -f')));
if (preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/D', $host) !== 1) {
    if ($statusView) { pmssPikkumiesOpenStatusEmit(false, false); return; }
    pmssPikkumiesOpenPage('error', 0);
    return;
}
$panelOrigin = 'https://'.$host;
$origin = $panelOrigin.'/user-'.$name.($ui === 'hermes' ? '/pikkumies-hermes/' : '/pikkumies/');
$launcherUrl = $panelOrigin.'/user-'.$name.'/pikkumiesOpen.php'.($ui === 'hermes' ? '?ui=hermes' : '');
$socket = $local.'/ui/ui.sock';
$started = isset($_GET['started']) && ctype_digit((string) $_GET['started']) ? (int) $_GET['started'] : time();
if (pmssPikkumiesOpenMoving($local)) {
    if ($statusView) { pmssPikkumiesOpenStatusEmit(true, false, $origin); return; }
    pmssPikkumiesOpenPage('moving', $started);
    return;
}
if (pmssPikkumiesOpenMemoryLow()) {
    if ($statusView) { pmssPikkumiesOpenStatusEmit(true, false, $origin, true); return; }
    pmssPikkumiesOpenPage('memory', $started);
    return;
}
$runtimeReady = is_file($home.'/.mcxPikkumies/pikkumies/include/.hermes-ready');
if (($_GET['view'] ?? '') === 'setup' && !$runtimeReady) {
    pmssPikkumiesOpenBackground($binary, 'post-update', $local.'/ui/setup.lock', $local.'/install.log');
    pmssPikkumiesOpenPage('setting-up', $started);
    return;
}
if (!$runtimeReady) {
    if ($statusView) { pmssPikkumiesOpenStatusEmit(true, false, $origin, true); return; }
    pmssPikkumiesOpenPage('setup', $started);
    return;
}
// Power user: Hermes' dashboard page is built once, in the background, before its first start. The build takes
// minutes and the dashboard start below waits seconds (Pikkumies ADR-0033 addendum 2026-10-21, `ui web-build`).
if ($ui === 'hermes' && !is_file($home.'/.mcxPikkumies/pikkumies/hermes/hermes_cli/web_dist/index.html')) {
    if ($statusView) { pmssPikkumiesOpenStatusEmit(true, false, $origin, true); return; }
    pmssPikkumiesOpenBackground($binary, 'ui web-build', $local.'/ui/web-build.lock', $local.'/ui/web-build.log');
    pmssPikkumiesOpenPage('setting-up', $started);
    return;
}
if ($statusView) {
    if ($ui === 'hermes') {
        $runner = $home.'/bin/pikkumiesHermesUi.php';
        $ready = false;
        if (is_file($runner) && !is_link($runner)) {
            exec('HOME='.escapeshellarg($home).' /usr/bin/php '.escapeshellarg($runner).' ready >/dev/null 2>&1', $unused, $readyRc);
            $ready = $readyRc === 0;
        }
        pmssPikkumiesOpenStatusEmit(true, $ready, $origin);
        return;
    }
    $rows = [];
    exec('/usr/bin/timeout --kill-after=1s 2s '.escapeshellarg($binary).' eternal list --json 2>/dev/null', $rows, $rowsRc);
    $eternals = $rowsRc === 0 ? json_decode(implode("\n", $rows), true) : null;
    $setup = false;
    $primaryRunning = false;
    if (is_array($eternals)) foreach ($eternals as $eternal) {
        if (is_array($eternal) && ($eternal['id'] ?? '') === 'pm1') {
            $setup = ($eternal['state'] ?? '') === 'waiting-for-setup';
            $primaryRunning = ($eternal['state'] ?? '') === 'running';
        }
    }
    // A live web UI alone does not mean Primary is running.
    pmssPikkumiesOpenStatusEmit(true, pmssPikkumiesOpenSocketLive($socket) && $primaryRunning, $origin, $setup);
    return;
}
if ($ui === 'hermes') {
    $runner = $home.'/bin/pikkumiesHermesUi.php';
    if (!is_file($runner) || is_link($runner)) { pmssPikkumiesOpenPage('error', $started); return; }
    exec('HOME='.escapeshellarg($home).' /usr/bin/php '.escapeshellarg($runner).' start '.escapeshellarg($origin).' >/dev/null 2>&1', $unused, $backendRc);
    if ($backendRc !== 0) { pmssPikkumiesOpenPage('error', $started); return; }
    // Single-use sign-in; the fragment reaches no server log. Without a token Hermes asks for its password.
    $token = pmssPikkumiesOpenTokenMint($home.'/.mcxPikkumies/pikkumies/local/ui/hermes/login-tokens');
    header('Cache-Control: no-store');
    header('Location: '.$panelOrigin.'/user-'.$name.'/hermesLogin.php?ui=pikkumies'.($token !== '' ? '#token='.$token : ''), true, 302);
    return;
}
$list = [];
exec(escapeshellarg($binary).' eternal list --json 2>/dev/null', $list, $listRc);
if ($listRc !== 0 || !is_array(json_decode(implode("\n", $list), true))) {
    pmssPikkumiesOpenPage('error', $started);
    return;
}
if (!pmssPikkumiesOpenStart($binary, $local, $socket, $panelOrigin, $panelOrigin, $launcherUrl)) {
    pmssPikkumiesOpenPage('ready', $started);
    return;
}
$token = pmssPikkumiesOpenTokenMint($local.'/ui/tokens');
if ($token === '') { pmssPikkumiesOpenPage('error', $started); return; }
// Old/incomplete skeleton deliveries and record failures retain the Basic path.
if (is_file(__DIR__.'/pikkumiesSocket.php')) {
    require_once __DIR__.'/pikkumiesSocket.php';
    pmssPikkumiesSocketIssue($home, $name);
}
header('Cache-Control: no-store');
header('Location: '.$origin.'?session=pm1#token='.$token, true, 302);
