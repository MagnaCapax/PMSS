<?php
/** Apply per-torrent Pushbullet flags through one fixed, account-local trusted request. @license GPL-3.0-only */
require_once __DIR__.'/scriptsInc.php';
pmssFrontendPostActionRequired();

/** Reply without exposing account paths or RPC diagnostics. */
function pmssRutorrentHistoryNotifyReply(int $status, string $message): void
{
    http_response_code($status);
    header('Content-Type: '.($status === 200 ? 'application/json' : 'text/plain').'; charset=UTF-8');
    exit($message);
}

$value = $_POST['v'] ?? null;
$joined = $_POST['hashes'] ?? null;
if (!is_string($value) || !in_array($value, ['', '1'], true)) {
    pmssRutorrentHistoryNotifyReply(400, 'Invalid notification flag');
}
if (!is_string($joined) || $joined === '') pmssRutorrentHistoryNotifyReply(400, 'Empty torrent selection');
$hashes = explode(',', $joined);
// Validate the complete selection before loading RPC support or changing any torrent.
foreach ($hashes as $hash) {
    if (preg_match('/\A[0-9a-fA-F]{40}\z/', $hash) !== 1) {
        pmssRutorrentHistoryNotifyReply(400, 'Invalid torrent hash');
    }
}

$rpc = __DIR__.'/rutorrent/php/xmlrpc.php';
if (!is_file($rpc) || !chdir(dirname($rpc))) pmssRutorrentHistoryNotifyReply(503, 'RPC unavailable');
// ruTorrent's relative includes and configuration globals require loading at file scope.
require_once $rpc;

$request = new rXMLRPCRequest();
foreach ($hashes as $hash) {
    $request->addCommand(new rXMLRPCCommand('d.custom.set', [strtoupper($hash), 'x-pushbullet', $value]));
}
if (!$request->success(true)) pmssRutorrentHistoryNotifyReply(502, 'Notification update failed');
pmssRutorrentHistoryNotifyReply(200, '{"error":null}');
