<?php
/** User-UID configuration and display state for secured toggle apps. */
function pmssToggleAppCustomerCatalog(): array
{
    return require __DIR__.'/toggleAppCatalog.php';
}

/** Keep credentials and configs private even when the caller has a loose umask. */
function pmssToggleAppPrivateWrite(string $path, string $contents): bool
{
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) return false;
    if (is_link($dir) || is_link($path)) return false;
    $tmp = @tempnam($dir, '.pmss-');
    if ($tmp === false) return false;
    $ok = @chmod($tmp, 0600) && @file_put_contents($tmp, $contents) === strlen($contents)
        && @rename($tmp, $path);
    if (!$ok) @unlink($tmp);
    return $ok;
}

/** Skip unchanged files: a rewrite bumps custom.d mtimes and the lighttpd watchdog restarts on that. */
function pmssToggleAppPrivateWriteIfChanged(string $path, string $contents): bool
{
    if (is_file($path) && !is_link($path) && (@fileperms($path) & 0777) === 0600
        && @file_get_contents($path) === $contents) return true;
    return pmssToggleAppPrivateWrite($path, $contents);
}

/**
 * Build upstream config formats from port-manager assignments. slskd's Soulseek
 * listener takes its own port on every address: peers must reach it, and the upstream
 * default port would collide between accounts on one host.
 */
function pmssToggleAppSlskdConfig(string $user, string $home, int $port, string $password, int $peerPort): array
{
    return array('.config/slskd/slskd.yml' => "web:\n  port: {$port}\n  ip_address: 127.0.0.1\n  https:\n    disabled: true\n  url_base: /user-{$user}/slskd\n  authentication:\n    disabled: false\n    username: {$user}\n    password: {$password}\nsoulseek:\n  listen_ip_address: 0.0.0.0\n  listen_port: {$peerPort}\n");
}

function pmssToggleAppCopypartyConfig(string $user, string $home, int $port, string $password, int $peerPort): array
{
    // Trust only lighttpd's loopback hop and its overwritten scheme header (ADR 0153).
    // Keep the rightmost forwarded IP, away from client-prepended spoofed values.
    $forwardedProtoHeader = pmssToggleAppCustomerCatalog()['copyparty']['forwardedProtoHeader'];
    return array('.config/copyparty/copyparty.conf' => "[global]\n  i: 127.0.0.1\n  p: {$port}\n  rp-loc: /user-{$user}/copyparty\n  xff-hdr: X-Forwarded-For\n  xff-src: 127.0.0.1\n  xf-proto: {$forwardedProtoHeader}\n  rproxy: -1\n\n[accounts]\n  {$user}: {$password}\n\n[/]\n  {$home}/data\n  accs:\n    A: {$user}\n");
}

/** qui serves its own URL prefix and stores its account database beside this file. */
function pmssToggleAppQuiConfig(string $user, string $home, int $port, string $password, int $peerPort): array
{
    $secretFile = '.pmss/apps/qui.session-secret';
    $configFile = '.config/qui/config.toml';
    foreach (array('.pmss', '.config', dirname($secretFile), dirname($configFile), $secretFile, $configFile) as $relative) {
        if (is_link($home.'/'.$relative)) return array();
    }
    $secret = null;
    if (file_exists($home.'/'.$secretFile)) {
        // Never replace an unreadable or damaged key: it protects existing instance credentials.
        if (!is_file($home.'/'.$secretFile)) return array();
        $secret = @file_get_contents($home.'/'.$secretFile);
    } elseif (file_exists($home.'/'.$configFile)) {
        if (!is_file($home.'/'.$configFile)) return array();
        $config = @file_get_contents($home.'/'.$configFile);
        if (!is_string($config)) return array();
        // Import only the root key, before any TOML table; all managed config is still regenerated.
        $root = preg_split('/^[ \t]*\[/m', $config, 2)[0];
        $count = preg_match_all('/^[ \t]*sessionSecret[ \t]*=[ \t]*(.*)$/m', $root, $matches);
        if ($count > 0) {
            $pattern = <<<'REGEX'
/^("(?:[^"\\\r\n]|\\.)*"|'[^'\r\n]*')[ \t]*(?:#[^\r\n]*)?$/D
REGEX;
            // Refuse unsupported/ambiguous values rather than silently rotating a migrated key.
            if ($count !== 1 || preg_match($pattern, trim($matches[1][0]), $value) !== 1) return array();
            $secret = $value[1][0] === "'" ? substr($value[1], 1, -1) : json_decode($value[1], true);
            if (!is_string($secret)) return array();
        }
    }
    if ($secret === null) $secret = bin2hex(random_bytes(32));
    if (!is_string($secret) || trim($secret) === '') return array();
    $encoded = json_encode($secret, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($encoded)) return array();
    // Write the independent key before the config/CLI, using the existing private-file validation.
    return array($secretFile => $secret,
        $configFile => "host = \"127.0.0.1\"\nport = {$port}\nbaseUrl = \"/user-{$user}/qui/\"\nsessionSecret = {$encoded}\ncheckForUpdates = false\ndisableSelfUpdate = true\n");
}

/** Scryer seeds its admin from the private password file only when it creates its database. */
function pmssToggleAppScryerConfig(string $user, string $home, int $port, string $password, int $peerPort): array
{
    return array(
        '.config/scryer/scryer.env' => "SCRYER_BIND=127.0.0.1:{$port}\nSCRYER_BASE_PATH=/user-{$user}/scryer\nSCRYER_AUTH_ENABLED=true\nSCRYER_ADMIN_USERNAME={$user}\nSCRYER_ADMIN_PASSWORD_FILE={$home}/.pmss/apps/scryer.pw\nSCRYER_DISABLE_DEFAULT_ADMIN=true\n",
        '.pmss/apps/scryer.pw' => $password."\n",
    );
}

/** Feed qui's account CLI through stdin so the secret never appears in argv. */
function pmssToggleAppQuiAccountCommand(string $binary, string $configDir, string $user, string $password, string $action): array
{
    $command = escapeshellarg($binary).' '.escapeshellarg($action).' --config-dir '.escapeshellarg($configDir)
        .' --username '.escapeshellarg($user);
    $process = @proc_open($command, array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
    if (!is_resource($process)) return array(false, '');
    try {
        fwrite($pipes[0], $password."\n");
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return array(proc_close($process) === 0, $output);
    } catch (\Throwable $error) {
        try {
            try {
                if (is_resource($pipes[0])) fclose($pipes[0]);
            } finally {
                try {
                    if (is_resource($pipes[1])) fclose($pipes[1]);
                } finally {
                    if (is_resource($pipes[2])) fclose($pipes[2]);
                }
            }
        } finally {
            // Only this invocation's unreaped child belongs to failure cleanup.
            // Pipe or termination faults must not skip the remaining cleanup.
            if (is_resource($process)) {
                try {
                    if (function_exists('proc_terminate')) @proc_terminate($process);
                } finally {
                    @proc_close($process);
                }
            }
        }
        throw $error;
    }
}

/** qui reports an existing account with exit 0 too; rotate before publishing the login. */
function pmssToggleAppQuiAccountSet(string $binary, string $configDir, string $user, string $password): bool
{
    list($created, $output) = pmssToggleAppQuiAccountCommand($binary, $configDir, $user, $password, 'create-user');
    if (strpos($output, 'User account already exists. Only one user account is allowed.') === false) return $created;
    list($changed) = pmssToggleAppQuiAccountCommand($binary, $configDir, $user, $password, 'change-password');
    return $changed;
}

/** Each renderer owns only its upstream format; the catalog chooses the renderer. */
function pmssToggleAppConfigs(string $app, string $user, string $home, int $port, string $password, int $peerPort): array
{
    $catalog = pmssToggleAppCustomerCatalog();
    if (!isset($catalog[$app])) return array();
    $renderer = $catalog[$app]['configRenderer'];
    return function_exists($renderer) ? $renderer($user, $home, $port, $password, $peerPort) : array();
}

/** Bootstrap runs as the account; watchdog repairs also stop stale app processes. */
function pmssToggleAppBootstrap(string $app, string $user, string $home, int $port, string $proxy, int $peerPort = 0, bool $restartOnChange = false): bool
{
    $catalog = pmssToggleAppCustomerCatalog();
    if (!isset($catalog[$app]) || preg_match('/^[a-z][a-z0-9]{0,7}$/D', $user) !== 1
        || $port < 2000 || $port > 38000 || ($home !== '/home/'.$user && getenv('PMSS_TEST_MODE') !== '1')) return false;
    $row = $catalog[$app];
    if ($row['extraPortServices'] !== array() && ($peerPort < 2000 || $peerPort > 38000 || $peerPort === $port)) return false;
    $login = $home.'/'.$row['loginFile'];
    $secured = $home.'/'.$row['securedMarker'];
    $proxyPath = $home.'/.lighttpd/custom.d/pmss-'.$app.'.conf';
    if (isset($row['dataDirectory']) && !is_dir($home.'/'.$row['dataDirectory'])
        && !@mkdir($home.'/'.$row['dataDirectory'], 0700, true)) return false;
    $saved = !is_link($login) && is_file($login) ? @file_get_contents($login) : false;
    $lines = is_string($saved) ? explode("\n", trim($saved)) : [];
    $password = count($lines) === 2 && $lines[0] === $user && preg_match('/^[a-f0-9]{48}$/D', $lines[1]) === 1 ? $lines[1] : '';
    $configs = pmssToggleAppConfigs($app, $user, $home, $port, $password, $peerPort);
    if (!isset($configs[$row['config']])) return false;
    $configValid = $password !== '' && (@fileperms($login) & 0777) === 0600;
    // qui keeps its single account in qui.db; without it the app would start with an empty user table.
    $quiDb = $home.'/'.dirname($row['config']).'/qui.db';
    if ($row['credentialMode'] === 'qui') $configValid = $configValid && is_file($quiDb) && !is_link($quiDb);
    foreach ($configs as $relative => $contents) {
        $path = $home.'/'.$relative;
        $configValid = $configValid && !is_link($path) && is_file($path)
            && (@fileperms($path) & 0777) === 0600 && @file_get_contents($path) === $contents;
    }
    $regenerated = !is_file($secured) || !$configValid;
    if ($regenerated) {
        // A previous marker must not authorize a start after a failed repair.
        if (is_file($secured) || is_link($secured)) @unlink($secured);
        if ($restartOnChange) {
            // Stop as the account, matching the native binary/script rather than its interpreter name.
            require_once __DIR__.'/scriptsInc.php';
            pmssCustomerNativeStop($row['binaries']);
        }
        // A seed-only store keeps its first password, so a new one would never sign in (#1242).
        $store = isset($row['credentialStore']) ? $home.'/'.$row['credentialStore'] : '';
        if ($password === '' || $store === '' || is_link($store) || !is_file($store)) $password = bin2hex(random_bytes(24));
        if ($row['credentialMode'] === 'qui') {
            // Keep one repair password across deadline fires, without publishing an unconfirmed login.
            $pending = $login.'.pending';
            if (file_exists($pending) || is_link($pending)) {
                if (is_link($pending) || !is_file($pending) || (@fileperms($pending) & 0777) !== 0600) return false;
                $savedPending = @file_get_contents($pending, false, null, 0, 50);
                if (!is_string($savedPending) || preg_match('/^[a-f0-9]{48}\n$/D', $savedPending) !== 1) return false;
                $password = substr($savedPending, 0, 48);
            } elseif (!pmssToggleAppPrivateWrite($pending, $password."\n")) return false;
        }
        foreach (pmssToggleAppConfigs($app, $user, $home, $port, $password, $peerPort) as $relative => $contents) {
            if (!pmssToggleAppPrivateWrite($home.'/'.$relative, $contents)) return false;
        }
        if ($row['credentialMode'] === 'qui') {
            $binary = $row['exe'];
            if (getenv('PMSS_TEST_MODE') === '1' && getenv('PMSS_TEST_QUI_BINARY')) $binary = getenv('PMSS_TEST_QUI_BINARY');
            if (!pmssToggleAppQuiAccountSet($binary, dirname($quiDb), $user, $password)) return false;
            if (!is_file($quiDb) || is_link($quiDb)) return false;
        }
        if (!pmssToggleAppPrivateWrite($login, $user."\n".$password."\n")) return false;
    }
    // Yield to a pre-existing matching URL conditional instead of shadowing it.
    $directory = dirname($proxyPath);
    if (!is_dir($directory) && !@mkdir($directory, 0700, true)) return false;
    $pattern = '^/user-'.$user.'/'.$app.'/';
    $siblings = @glob($directory.'/*.conf');
    if ($siblings === false) return false;
    foreach ($siblings as $sibling) {
        if ($sibling === $proxyPath) continue;
        if (is_link($sibling) || !is_file($sibling) || !is_readable($sibling)) return false;
        $other = @file_get_contents($sibling);
        if (!is_string($other)) return false;
        if (strpos($other, $pattern) !== false) {
            if (is_file($proxyPath) && !is_link($proxyPath)) @unlink($proxyPath);
            return false;
        }
    }
    if (!pmssToggleAppPrivateWriteIfChanged($proxyPath, $proxy)) return false;
    // Reset crash history only after successful regeneration; unchanged passes never request a restart.
    if ($restartOnChange && $regenerated && !pmssToggleAppRestartSignal($app, $home)) return false;
    if (!pmssToggleAppPrivateWriteIfChanged($secured, "secured\n")) return false;
    // Retain retry state through login/route/marker publication; leftover cleanup is safe to retry.
    if ($row['credentialMode'] === 'qui') @unlink($login.'.pending');
    return true;
}

/** Publish only the fixed four-state vocabulary for the owner-facing panel. */
function pmssToggleAppStateWrite(string $app, string $state, string $home): bool
{
    $catalog = pmssToggleAppCustomerCatalog();
    if (!isset($catalog[$app])
        || !in_array($state, ['running', 'stopped', 'not secured', 'gave up'], true)) return false;
    return pmssToggleAppPrivateWrite($home.'/'.$catalog[$app]['stateFile'], $state."\n");
}

/**
 * A Bearer-token app (Scryer, slskd) signs in behind the panel session login (ADR 0111, 2026-12-24), which needs
 * lighttpd's Lua module (mod_magnet). Without it every token call of the app is answered 403, so turning the app
 * on would leave it broken. The route stays behind the panel login either way; the update that installs the package
 * is what changes the answer. Customer PHP cannot read /scripts, so this list is kept in parity with
 * PMSS_LIGHTTPD_PANEL_SESSION_MAGNET_MODULE_GLOBS (a test compares the two answers on the real host).
 */
function pmssToggleAppNeedsServerUpdate(array $row, ?array $modulePaths = null): bool
{
    if (empty($row['bearerAuthorization'])) return false;
    if ($modulePaths === null) {
        $modulePaths = array();
        foreach (array('/usr/lib/lighttpd/mod_magnet.so', '/usr/lib/*/lighttpd/mod_magnet.so', '/usr/lib*/lighttpd/mod_magnet.so') as $glob) {
            $modulePaths = array_merge($modulePaths, glob($glob) ?: array());
        }
    }
    foreach ($modulePaths as $path) {
        if (is_string($path) && is_file($path) && is_readable($path)) return false;
    }
    return true;
}

/** Atomic replacement changes the marker inode without root reading a home file. */
function pmssToggleAppRestartSignal(string $app, string $home): bool
{
    $catalog = pmssToggleAppCustomerCatalog();
    if (!isset($catalog[$app])) return false;
    return pmssToggleAppPrivateWrite($home.'/'.$catalog[$app]['restartFile'], "restart\n");
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    $entry = function_exists('posix_getpwuid') ? posix_getpwuid(posix_geteuid()) : false;
    $user = is_array($entry) ? (string) ($entry['name'] ?? '') : '';
    $home = '/home/'.$user;
    $action = (string) ($argv[1] ?? '');
    if ($action === 'state') $ok = pmssToggleAppStateWrite((string) ($argv[2] ?? ''), (string) ($argv[3] ?? ''), $home);
    elseif ($action === 'bootstrap') {
        $proxy = base64_decode((string) ($argv[4] ?? ''), true);
        $ok = is_string($proxy) && strlen($proxy) < 8192 && pmssToggleAppBootstrap((string) ($argv[2] ?? ''), $user, $home, (int) ($argv[3] ?? 0), $proxy, (int) ($argv[5] ?? 0), ($argv[6] ?? '') === '--restart-on-change');
    } else $ok = false;
    exit($ok ? 0 : 1);
}
