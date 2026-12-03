<?php
/** Fixed, account-local trusted remove-with-data action. @license GPL-3.0-only */

require_once __DIR__.'/../../php/xmlrpc.php';

/** Send a JSON result without exposing RPC diagnostics or torrent paths. */
function erasedataReply(int $status, ?string $error = null): void
{
    http_response_code($status);
    cachedEcho(safe_json_encode(['error' => $error]), 'application/json');
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    erasedataReply(405, 'POST required');
}

// A custom request header cannot be sent cross-site without a preflight, so a page on another
// origin cannot make a logged-in browser delete data. The ruTorrent XHR sends it on same-origin calls.
if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest') {
    erasedataReply(403, 'Same-origin request required');
}

$hashes = $_POST['hash'] ?? null;
$mode = $_POST['mode'] ?? null;
if (!is_array($hashes) || !$hashes || !in_array($mode, ['1', '2'], true)) {
    erasedataReply(400, 'Invalid hashes or delete mode');
}
// Validate the entire selection before making any changes to rTorrent.
foreach ($hashes as &$hash) {
    if (!is_string($hash) || preg_match('/\A[0-9a-fA-F]{40}\z/', $hash) !== 1) {
        erasedataReply(400, 'Invalid torrent hash');
    }
    $hash = strtoupper($hash);
}
unset($hash);

$enableForceDeletion = false;
eval(getPluginConf('erasedata'));
$flag = ($mode === '2' && $enableForceDeletion) ? '2' : '1';
foreach ($hashes as $hash) {
    // Each request has one fixed command: a failed flag must never reach erase.
    foreach ([
        ['d.custom5.set', [$hash, $flag]],
        ['d.delete_tied', [$hash]],
        ['d.erase', [$hash]],
    ] as [$command, $parameters]) {
        $request = new rXMLRPCRequest(new rXMLRPCCommand($command, $parameters));
        if (!$request->success(true)) {
            erasedataReply(502, 'Remove with data failed');
        }
    }
}
erasedataReply(200);
