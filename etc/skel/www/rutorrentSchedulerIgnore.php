<?php
/** Apply scheduler exemptions with fixed, account-local trusted RPC commands. @license GPL-3.0-only */
require_once __DIR__.'/scriptsInc.php';
pmssFrontendPostActionRequired();

/** Reply without exposing RPC diagnostics or account paths. */
function pmssRutorrentSchedulerReply(int $status, string $message): void
{
    http_response_code($status);
    header('Content-Type: '.($status === 200 ? 'application/json' : 'text/plain').'; charset=UTF-8');
    exit($message);
}

/** Send one server-selected command, keeping fault state separate for every step. */
function pmssRutorrentSchedulerCall(string $command, array $parameters): bool
{
    return (new rXMLRPCRequest(new rXMLRPCCommand($command, $parameters)))->success(true);
}

$selection = [];
foreach (['on' => 1, 'off' => ''] as $field => $flag) {
    $joined = array_key_exists($field, $_POST) ? $_POST[$field] : '';
    if (!is_string($joined)) pmssRutorrentSchedulerReply(400, 'Invalid torrent selection');
    if ($joined === '') continue;
    // Validate both complete fields before loading the RPC bootstrap or changing a torrent.
    foreach (explode(',', $joined) as $hash) {
        if (preg_match('/\A[0-9a-fA-F]{40}\z/', $hash) !== 1) {
            pmssRutorrentSchedulerReply(400, 'Invalid torrent hash');
        }
        $selection[] = [strtoupper($hash), $flag];
    }
}
if (!$selection) pmssRutorrentSchedulerReply(400, 'Empty torrent selection');

// Complete a stop/start pair even after the browser times out or disconnects.
ignore_user_abort(true);
set_time_limit(0);
$rpc = __DIR__.'/rutorrent/php/xmlrpc.php';
if (!is_file($rpc) || !chdir(dirname($rpc))) pmssRutorrentSchedulerReply(503, 'RPC unavailable');
// ruTorrent's relative includes and configuration globals require file-scope loading in its PHP directory.
require_once $rpc;

$failed = 0;
foreach ($selection as [$hash, $flag]) {
    $request = new rXMLRPCRequest(new rXMLRPCCommand('d.is_active', [$hash]));
    if (!$request->success(true) || !in_array($request->val[0] ?? null, ['0', '1'], true)) {
        ++$failed;
        continue;
    }
    $active = $request->val[0] === '1';
    $ok = true;
    if ($active) $ok = pmssRutorrentSchedulerCall('d.stop', [$hash]);
    $nameSet = pmssRutorrentSchedulerCall('d.throttle_name.set', [$hash, $flag === 1 ? 'NULL' : '']);
    // A missing stop reply does not prove it stayed active: always attempt the matching start.
    if ($active) $ok = pmssRutorrentSchedulerCall('d.start', [$hash]) && $ok;
    if ($nameSet) $ok = pmssRutorrentSchedulerCall('d.custom.set', [$hash, 'sch_ignore', $flag]) && $ok;
    if (!$nameSet || !$ok) ++$failed;
}
if ($failed) pmssRutorrentSchedulerReply(502, 'Scheduler ignore failed for '.$failed.' torrent(s)');
pmssRutorrentSchedulerReply(200, '{"error":null}');
