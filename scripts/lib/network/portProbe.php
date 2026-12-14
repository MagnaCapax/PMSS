<?php
/** Probe non-privileged TCP ports on loopback and wildcard IPv4. @license GPL-3.0-only */

require_once __DIR__.'/../runtime.php';

/** Ask the kernel whether both lighttpd bind addresses are available, outside allocator policy. */
function pmssNetworkPortBindIsAvailable(int $port): bool
{
    // Even root must never probe a privileged port from a malformed reservation.
    if (!pmssNetworkPortInRange($port, 1024, 65535)) return false;
    foreach (array('127.0.0.1', '0.0.0.0') as $address) {
        $errno = 0;
        $error = '';
        $server = @stream_socket_server(
            sprintf('tcp://%s:%d', $address, $port),
            $errno,
            $error,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN
        );
        // Only a live stream and a confirmed close establish a completed bind probe.
        if (!is_resource($server) || get_resource_type($server) !== 'stream') return false;
        if (fclose($server) !== true) return false;
    }
    return true;
}
