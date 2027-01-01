<?php
/** Account-side rclone web UI address and frontend toggle. @license GPL-3.0-only */

/**
 * Choose the address the account's rclone web UI listens on.
 *
 * An rclone that authenticates unix-socket clients (1.69.0 and later) serves on a socket inside a directory only
 * the account can enter; an older one keeps its loopback port.
 * The version probe runs as the account, so root never runs the account's rclone. Null: no usable address.
 *
 * @param callable(string):string $run runs a shell command as the account and returns its output
 * @return array{prepare:string,address:string}|null shell prefix to run first and the --rc-addr value
 */
function pmssRcloneAddress(string $home, ?int $port, callable $run): ?array
{
    $home = rtrim($home, '/');
    $directory = $home.'/.lighttpd/rclone';
    $socket = $directory.'/rc.sock';
    // The socket path must fit sockaddr_un; rclone before 1.69.0 skips authentication on sockets, so only the
    // first line of a plain release version counts (a pre-release of 1.69.0 may not carry the check).
    $first = trim((string) strtok((string) $run('timeout --kill-after=2 5 rclone version 2>/dev/null | head -c 256'), "\n"));
    $socketMode = strlen($socket) <= 107
        && preg_match('/^rclone v([0-9]+\.[0-9]+\.[0-9]+)$/', $first, $version) === 1
        && version_compare($version[1], '1.69.0', '>=');
    if ($socketMode) {
        // Repair existing folders too; only this start path removes a leftover node when no web UI runs.
        return ['prepare' => 'umask 077; mkdir -p -m 0700 -- '.escapeshellarg($directory).' && chmod 0700 -- '.escapeshellarg($directory).' && rm -f -- '.escapeshellarg($socket).' && ',
            'address' => escapeshellarg('unix://'.$socket), 'socket' => $socket];
    }
    if ($port === null || $port < 1 || $port > 65535) return null;

    return ['prepare' => '', 'address' => '127.0.0.1:'.$port, 'socket' => ''];
}

/** True when something accepts connections on the socket: the web UI is already up and is not started again. */
function pmssRcloneSocketAnswers(string $socket): bool
{
    $stream = @stream_socket_client('unix://'.$socket, $errorCode, $errorText, 1);
    if ($stream === false) return false;
    fclose($stream);
    return true;
}

// The root cron script loads this file for the function above only.
if (defined('PMSS_RCLONE_LIBRARY_ONLY')) return;
require_once __DIR__.'/scriptsInc.php';
/** Lightweight frontend toggle for rclone. */

pmssFrontendToggleAction(
    '../.rcloneEnable',
    static function () {
        $port = (int) (pmssCustomerTrimmedFileRead('../.rclonePort', true) ?? '');
        $address = pmssRcloneAddress(dirname(__DIR__), $port > 0 ? $port : null, static function (string $command): string {
            return (string) shell_exec($command);
        });
        if ($address === null) {
            // Without a provisioned port rclone would bind 127.0.0.1:0 (random
            // port) and the lighttpd proxy could never reach it.
            echo 'rclone port not provisioned; cannot start rclone web GUI.';
            return;
        }
        // The start below replaces the socket node: leave a running web UI alone.
        if ($address['socket'] !== '' && pmssRcloneSocketAnswers($address['socket'])) {
            echo 'rclone web GUI is already running.';
            return;
        }
        pmssFrontendShellExec($address['prepare']."nohup /usr/bin/setsid rclone rcd --rc-web-gui --rc-addr {$address['address']} --rc-htpasswd /home/$(whoami)/.lighttpd/.htpasswd --rc-baseurl user-$(whoami)/rclone/ --log-file /home/$(whoami)/.rcloneLog --log-level INFO >> /dev/null 2>&1 &");
    },
    static function () { pmssCustomerNativeStop(pmssCustomerManagedAppDefinitions()['rclone']['binaries']); }
);
