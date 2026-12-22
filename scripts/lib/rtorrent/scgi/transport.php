<?php
/**
 * Unix-socket transport for rTorrent SCGI XML-RPC calls.
 */

require_once __DIR__.'/xmlrpc.php';

/**
 * Most bytes of reply the transport returns (1 MiB). Both root-side callers (watchdogScgi.php, watchdog.php) read one
 * scalar, so a longer reply fails like a timeout.
 */
if (!defined('RTORRENT_SCGI_MAX_RESPONSE_BYTES')) define('RTORRENT_SCGI_MAX_RESPONSE_BYTES', 1048576);

/**
 * Send an SCGI request to a Unix socket and return the raw response.
 *
 * @return string|false
 */
function rtorrentScgiSend(string $socketPath, string $request, int $timeout = 5)
{
    // Path terminators must not reach filesystem/socket APIs; request NULs are SCGI framing.
    if ($socketPath === '' || strpos($socketPath, "\0") !== false || $request === '' || $timeout < 1) {
        return false;
    }
    if (!file_exists($socketPath) || @filetype($socketPath) !== 'socket') {
        return false;
    }

    $socket = @fsockopen('unix://' . $socketPath, 0, $errno, $errstr, $timeout);
    if ($socket === false) {
        return false;
    }
    // Own the socket until every return or thrown I/O failure has unwound.
    try {
        if (!stream_set_timeout($socket, $timeout)) {
            return false;
        }

        $written = @fwrite($socket, $request);
        if ($written === false || $written < strlen($request)) {
            return false;
        }

        $response = '';
        // The per-read timeout restarts with every byte, so the whole reply gets its own deadline.
        $deadline = microtime(true) + 3 * $timeout;
        while (!feof($socket)) {
            $chunk = @fread($socket, 4096);
            if ($chunk === false) {
                break;
            }
            $response .= $chunk;
            if (strlen($response) > RTORRENT_SCGI_MAX_RESPONSE_BYTES || microtime(true) > $deadline) {
                return false;
            }

            $meta = stream_get_meta_data($socket);
            if (!empty($meta['timed_out'])) {
                return false;
            }
        }

        return $response;
    } finally {
        @fclose($socket);
    }
}

/**
 * Send an XML-RPC call and decode the first response value.
 *
 * @param array<int, mixed> $params
 * @return mixed False on transport/decode failure, otherwise decoded value.
 */
function rtorrentScgiCall(string $socketPath, string $method, array $params = [], int $timeout = 5)
{
    $response = rtorrentScgiSend(
        $socketPath,
        rtorrentScgiFormatRequest(rtorrentScgiFormatXmlrpcParamsCall($method, $params)),
        $timeout
    );

    return $response === false ? false : rtorrentScgiDecodeResponse($response);
}
