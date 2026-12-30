<?php
/** Resolve an account's running, labelled rootless Docker WebUI port. */

require_once __DIR__.'/../runtime/environment.php';
require_once __DIR__.'/../log.php';
require_once __DIR__.'/../user/identity.php';

/**
 * Accept only a running client with the expected label and loopback publish.
 *
 * @param array<string,mixed> $container
 */
function pmssLighttpdDockerClientPortFromInspect(array $container, string $app): ?int
{
    $ports = ['transmission' => '9091/tcp', 'qbittorrent' => '8080/tcp'];
    if (!isset($ports[$app]) || ($container['Name'] ?? null) !== '/'.$app
        || ($container['State']['Running'] ?? null) !== true
        || ($container['Config']['Labels']['pmss.client'] ?? null) !== $app) {
        return null;
    }

    $bindings = $container['NetworkSettings']['Ports'][$ports[$app]] ?? null;
    if (!is_array($bindings) || count($bindings) !== 1 || !is_array($bindings[0])
        || ($bindings[0]['HostIp'] ?? null) !== '127.0.0.1') {
        return null;
    }
    $port = $bindings[0]['HostPort'] ?? null;
    return is_string($port) && ctype_digit($port) && pmssNetworkPortInRange((int) $port, 1024)
        ? (int) $port : null;
}

/**
 * Map a finished `timeout ... docker container inspect` run to what the lookup reads from it.
 * timeout(1) exits 124 when the deadline passed and 137 when it had to kill the client after --kill-after.
 *
 * @param array<int,string> $output
 * @return string|false|null the one JSON line; null when Docker answered without a usable client; false when it did not answer in time
 */
function pmssLighttpdDockerInspectOutcome(int $rc, array $output)
{
    if ($rc === 124 || $rc === 137) return false;
    return $rc === 0 && count($output) === 1 ? $output[0] : null;
}

/**
 * Read Docker inspect as the account so root never consults another daemon.
 * An inspect callable returns the JSON line, null for no usable answer, or false for no answer in time.
 * $timedOut tells a daemon that did not answer (wedged: its client may still run) from one that answered "no client".
 */
function pmssLighttpdDockerClientPort(string $user, string $app, ?callable $inspect = null, ?bool &$timedOut = null): ?int
{
    $timedOut = false;
    if (!pmssValidateUsername($user) || !in_array($app, ['transmission', 'qbittorrent'], true)) {
        return null;
    }
    if ($inspect === null) {
        $account = function_exists('posix_getpwnam') ? posix_getpwnam($user) : false;
        if (!is_array($account) || !isset($account['uid'])) return null;
        $socket = '/run/user/'.(int) $account['uid'].'/docker.sock';
        if (@filetype($socket) !== 'socket') return null;
        // Select only identity and published-port fields; inspect must not expose env secrets.
        $format = '{"Name":{{json .Name}},"State":{"Running":{{json .State.Running}}},'
            .'"Config":{"Labels":{{json .Config.Labels}}},'
            .'"NetworkSettings":{"Ports":{{json .NetworkSettings.Ports}}}}';
        $command = 'DOCKER_HOST='.escapeshellarg('unix://'.$socket)
            .' timeout --kill-after=1s 5s docker container inspect --format '.escapeshellarg($format).' '.escapeshellarg($app);
        $inspect = static function () use ($user, $command) {
            $output = [];
            $rc = 1;
            exec(pmssBuildUserShellCommand($user, $command).' 2>/dev/null', $output, $rc);
            return pmssLighttpdDockerInspectOutcome($rc, $output);
        };
    }
    $raw = $inspect();
    $timedOut = $raw === false;
    $container = is_string($raw) ? pmssJsonDecodeAssoc($raw) : null;
    return $container !== null ? pmssLighttpdDockerClientPortFromInspect($container, $app) : null;
}
