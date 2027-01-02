<?php
/** Account-owned vanilla Hermes runtime. */
require_once __DIR__.'/pmssAccountAgent.php';
require_once __DIR__.'/pmssHermesRelay.php';

// v0.22.7 measured 93,036 new files on a QA VM (2026-11-04), peak equal to final; about 7% headroom.
const HERMES_REQUIRED_FILES = 100000;

function pmssHermesPaths(string $home): array
{
    $base = $home.'/.hermes';
    return array('home' => $home, 'base' => $base, 'tree' => $base.'/hermes-agent',
        'exe' => $home.'/.local/bin/hermes', 'env' => $base.'/pmss-dashboard.env',
        'port' => $base.'/pmss-dashboard.port', 'pid' => $base.'/pmss-dashboard.pid',
        'disabled' => $base.'/pmss-dashboard.disabled', 'keepRunning' => $base.'/pmss-keep-running',
        'socket' => $base.'/pmss-dashboard.sock', 'relayPid' => $base.'/pmss-relay.pid');
}

/** Keep the independent service credentials in a private account file. */
function pmssHermesEnv(array $paths, string $publicUrl): array
{
    $file = $paths['env'];
    if (!pmssAgentPrivateFileIsSafe($file, 2048)) throw new RuntimeException('Dashboard credential file is absent or insecure');
    $raw = (string) file_get_contents($file);
    if (!preg_match('/^HERMES_DASHBOARD_BASIC_AUTH_PASSWORD=([a-f0-9]{64})\nHERMES_DASHBOARD_BASIC_AUTH_SECRET=([a-f0-9]{64})\n?$/D', $raw, $m))
        throw new RuntimeException('Dashboard credential file is invalid');
    return array('HOME' => $paths['home'], 'PATH' => '/usr/local/bin:/usr/bin:/bin',
        'HERMES_HOME' => $paths['base'], 'HERMES_DASHBOARD_PUBLIC_URL' => $publicUrl,
        'HERMES_GATEWAY_LOCK_DIR' => $paths['base'].'/locks',
        'HERMES_DASHBOARD_BASIC_AUTH_PASSWORD' => $m[1],
        'HERMES_DASHBOARD_BASIC_AUTH_SECRET' => $m[2]);
}

/** Require this UID and the installer's dashboard tree before signalling a process. */
function pmssHermesOwnsDashboard(array $paths, string $pid): bool
{
    $cmd = pmssAgentProcessCommandRead($pid);
    return $cmd !== null && strpos($cmd, $paths['tree']) !== false && strpos($cmd, 'dashboard') !== false;
}

/** Resolve only the recorded PID; an upstream restart is handled by stop, never adopted. */
function pmssHermesRunningPid(array $paths): ?int
{
    clearstatcache(true, $paths['pid']);
    $raw = is_file($paths['pid']) && !is_link($paths['pid']) ? trim((string) file_get_contents($paths['pid'])) : '';
    if (!preg_match('/^[1-9][0-9]*$/D', $raw)) return null;
    return pmssHermesOwnsDashboard($paths, $raw) ? (int) $raw : null;
}

function pmssHermesStop(array $paths, bool $gateway = true): void
{
    pmssHermesRelayStop($paths['relayPid'], $paths['socket']);
    $readers = array(function () use ($paths) { return pmssHermesRunningPid($paths); });
    if ($gateway && is_file($paths['keepRunning']) && !is_link($paths['keepRunning']))
        $readers[] = function () use ($paths) { return pmssHermesGatewayPid($paths); };
    foreach ($readers as $read) {
        $pid = $read();
        if ($pid !== null) {
            posix_kill($pid, SIGTERM);
            for ($i = 0; $i < 20 && $read() === $pid; ++$i) usleep(100000);
            if ($read() === $pid) posix_kill($pid, SIGKILL);
        }
    }
    // Hermes update can restart the dashboard without updating our PID file.
    $port = pmssAgentReservedPort($paths['home'].'/.media-stack-port-hermes');
    if ($port === null) return;
    $pid = pmssAgentTcpListenerPid($port);
    if ($pid === null) return;
    foreach (array(SIGTERM, SIGKILL) as $signal) {
        if (pmssAgentTcpListenerPid($port) !== $pid || !pmssHermesOwnsDashboard($paths, (string) $pid)) return;
        posix_kill($pid, $signal);
        // One second for TERM, one for KILL; recheck both listener and identity before escalation.
        for ($i = 0; $i < 10 && pmssAgentTcpListenerPid($port) === $pid; ++$i) usleep(100000);
    }
}

/** Read the upstream JSON PID record and recheck this UID before every signal. */
function pmssHermesGatewayPid(array $paths): ?int
{
    $file = $paths['base'].'/gateway.pid';
    clearstatcache(true, $file);
    $data = is_file($file) && !is_link($file) ? json_decode((string) @file_get_contents($file), true) : null;
    $pid = is_array($data) ? ($data['pid'] ?? null) : null;
    if (!is_int($pid) || $pid < 1) return null;
    $cmd = pmssAgentProcessCommandRead((string) $pid);
    // Both words: a reused PID can be another agent's gateway.
    return $cmd !== null && strpos($cmd, 'hermes') !== false && strpos($cmd, 'gateway') !== false ? $pid : null;
}

/**
 * Ensure starts a detached gateway without the client idle-exit flag. The gateway serves its own API behind the sign-in
 * that config.yaml asks for, so it needs the dashboard's credentials or it stops itself seconds after the start.
 */
function pmssHermesGatewayEnsure(array $paths): void
{
    if (pmssHermesGatewayPid($paths) !== null) return;
    pmssHermesEnv($paths, ''); // refuses a missing or readable-by-others credential file
    $script = '. "$1"; export HERMES_DASHBOARD_BASIC_AUTH_PASSWORD HERMES_DASHBOARD_BASIC_AUTH_SECRET; '
        .'exec "$2" gateway ensure';
    list($rc) = pmssAgentRun(array('/usr/bin/setsid', '/usr/bin/env', '-i', 'HOME='.$paths['home'],
        'PATH=/usr/local/bin:/usr/bin:/bin', 'HERMES_HOME='.$paths['base'],
        'HERMES_GATEWAY_LOCK_DIR='.$paths['base'].'/locks', '/bin/sh', '-c', $script, 'sh', $paths['env'], $paths['exe']));
    if ($rc !== 0) throw new RuntimeException('Hermes gateway could not start');
}

/** A direct loopback request must be denied before the proxy route opens. */
function pmssHermesGateProbe(int $port): bool
{
    $context = stream_context_create(array('http' => array('timeout' => 2, 'ignore_errors' => true,
        'follow_location' => 0, 'header' => "Host: 127.0.0.1\r\n")));
    $body = @file_get_contents('http://127.0.0.1:'.$port.'/api/auth/me', false, $context);
    $status = $http_response_header[0] ?? '';
    return $body !== false && preg_match('/^HTTP\/1\.[01] 401(?: |$)/', $status) === 1;
}

/** Only the existing server origin and this account's panel path are valid (ADR 0150). */
function pmssHermesPanelUrl(string $user, string $host): string
{
    if (!preg_match('/^[a-z][a-z0-9]{0,7}$/D', $user)
        || !preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $host))
        throw new RuntimeException('A valid panel hostname and account are required');
    return 'https://'.$host.'/user-'.$user.'/hermes/';
}

/** Resolve the host locally; neither request headers nor billing identities select it. */
function pmssHermesPublicUrl(string $home): string
{
    return pmssHermesPanelUrl(basename($home), strtolower(trim((string) @shell_exec('/bin/hostname -f'))));
}

/** The listener's PID and HTTP gate are checked on every open. */
function pmssHermesBackendReady(array $paths, int $port): bool
{
    $pid = pmssHermesRunningPid($paths);
    if ($pid === null) return false;
    return strpos(implode("\n", pmssAgentTcpListenerRows($port)), 'pid='.$pid.',') !== false
        && pmssHermesGateProbe($port);
}

function pmssHermesListenerReady(array $paths, int $port): bool
{
    return pmssHermesBackendReady($paths, $port) && pmssHermesRelayReady($paths['socket']);
}

/** Spawn with only approved environment keys; no secret enters argv. */
function pmssHermesStartCommand(array $paths, string $url, int $port, string $log): string
{
    $script = '. "$1"; export HERMES_DASHBOARD_BASIC_AUTH_PASSWORD HERMES_DASHBOARD_BASIC_AUTH_SECRET; '
        .'exec "$2" dashboard --isolated --host 127.0.0.1 --port "$3" --no-open --skip-build';
    // Its own session: a process left in php-cgi's group dies when php-cgi recycles (live QA 2026-10-21).
    return '/usr/bin/setsid nohup /usr/bin/env -i HOME='.escapeshellarg($paths['home'])
        .' PATH=/usr/local/bin:/usr/bin:/bin HERMES_HOME='.escapeshellarg($paths['base'])
        .' HERMES_GATEWAY_LOCK_DIR='.escapeshellarg($paths['base'].'/locks')
        .' HERMES_DASHBOARD_PUBLIC_URL='.escapeshellarg($url)
        .' /bin/sh -c '.escapeshellarg($script).' sh '.escapeshellarg($paths['env'])
        .' '.escapeshellarg($paths['exe']).' '.escapeshellarg((string) $port)
        .' </dev/null >>'.escapeshellarg($log).' 2>&1 & echo $!';
}

/** Spawn with only approved environment keys; no secret enters argv. */
function pmssHermesStart(array $paths): void
{
    if (!is_file($paths['exe']) || is_link($paths['exe'])) throw new RuntimeException('Hermes is not installed');
    $port = pmssAgentReservedPort($paths['home'].'/.media-stack-port-hermes');
    if ($port === null) throw new RuntimeException('No reserved Hermes port');
    if (is_link($paths['disabled']) || is_link($paths['port'])) throw new RuntimeException('Dashboard state is unsafe');
    $url = pmssHermesPublicUrl($paths['home']);
    if (pmssHermesRunningPid($paths) !== null) {
        // A relay from before the sign-in exchange keeps forwarding but cannot sign in; it is replaced below.
        if (pmssHermesListenerReady($paths, $port)
            && pmssHermesRelayCurrent($paths['relayPid'], $paths['socket'], $paths['env'])) return;
        if (pmssHermesBackendReady($paths, $port)
            && pmssHermesRelayStart($paths['home'], $paths['relayPid'], $paths['socket'], $port, $paths['env'])) return;
        pmssHermesStop($paths, false);
        throw new RuntimeException('Dashboard login gate is unavailable');
    }
    pmssHermesStop($paths, false);
    if (pmssAgentTcpListenerRows($port) !== array())
        throw new RuntimeException('Reserved port '.$port.' is held by another process');
    pmssHermesEnv($paths, $url);
    $log = $paths['base'].'/logs/pmss-dashboard.log';
    if (!is_dir(dirname($log))) mkdir(dirname($log), 0700, true);
    if (!is_dir($paths['base'].'/locks')) mkdir($paths['base'].'/locks', 0700);
    $command = pmssHermesStartCommand($paths, $url, $port, $log);
    $process = proc_open($command, array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, array());
    if (!is_resource($process)) throw new RuntimeException('Dashboard could not launch');
    try {
        fclose($pipes[0]);
        $pid = trim((string) stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
    } catch (\Throwable $error) {
        // PID capture owns the launcher's pipes and child until reaping completes.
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
            // A pipe-close fault must not skip reaping; an already-reaped child is left alone.
            if (is_resource($process)) proc_close($process);
        }
        throw $error;
    }
    if (!preg_match('/^[1-9][0-9]*$/D', $pid)) throw new RuntimeException('Dashboard did not return a PID');
    file_put_contents($paths['pid'], $pid."\n");
    file_put_contents($paths['port'], $port."\n");
    // A cold Hermes dashboard start took about 20 s to listen on an idle test seedbox (2026-10-21); the Pikkumies
    // start, which waited 10 s, stopped it before it bound. Wait up to 60 s (the account php.ini allows 90).
    for ($i = 0; $i < 600; ++$i) {
        if (pmssHermesBackendReady($paths, $port)) {
            if (pmssHermesRelayStart($paths['home'], $paths['relayPid'], $paths['socket'], $port, $paths['env'])) return;
            break;
        }
        usleep(100000);
    }
    pmssHermesStop($paths, false);
    throw new RuntimeException('Dashboard login gate did not start');
}
