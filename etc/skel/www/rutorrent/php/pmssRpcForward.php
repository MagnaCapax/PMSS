<?php
/** External-client forwarding; all helpers stay in the customer tree (ADR 0016). @license GPL-3.0-only */

/**
 * Require an owner-authenticated non-browser POST before inspecting client XML.
 *
 * Only the web server's own record of a successful Basic login counts (AUTH_TYPE): an Authorization
 * header or PHP_AUTH_* value is client-chosen bytes. A request the panel session gate let through
 * (cookie or its PMSS_PANEL_AUTH marker) never qualifies.
 */
function pmssRutorrentRpcSender(array $server, array $cookies, string $owner): bool
{
    if ($owner === '' || ($server['REQUEST_METHOD'] ?? '') !== 'POST'
        || ($server['REMOTE_USER'] ?? '') !== $owner || ($server['CONTENT_TYPE'] ?? '') !== 'text/xml'
        || array_key_exists('HTTP_ORIGIN', $server) || array_key_exists('pmss_panel_session', $cookies)
        || array_key_exists('PMSS_PANEL_AUTH', $server)) {
        return false;
    }
    foreach ($server as $name => $value) {
        if (stripos($name, 'HTTP_SEC_FETCH_') === 0) return false;
    }
    // Check the raw cookie too: PHP's cookie-name normalization is not an auth boundary. A regex error refuses.
    if (preg_match('/(?:^|;)\s*pmss_panel_session\s*=/', $server['HTTP_COOKIE'] ?? '') !== 0) return false;
    return strcasecmp($server['AUTH_TYPE'] ?? '', 'Basic') === 0;
}

/**
 * The daemon's version number in ruTorrent's own form (0.16.25 is 0x1019).
 *
 * The browser-built cache has none on an account whose panel was never opened and may hold an older
 * build after a client switch, so below 0.16 the daemon is asked once through an untrusted send of a
 * getter it allows there. An unreadable answer is 0: the request then keeps the legacy bytes.
 */
function pmssRutorrentRpcVersion(): int
{
    $cached = rTorrentSettings::get()->iVersion;
    if (is_int($cached) && $cached >= 0x1000) return $cached;
    $request = new rXMLRPCRequest(new rXMLRPCCommand('system.client_version'));
    if (!$request->success(false) || !isset($request->val[0]) || !is_string($request->val[0])
        || preg_match('/^(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/D', $request->val[0], $match) !== 1
        || max($match[1], $match[2], $match[3]) > 255) return 0;
    return ($match[1] << 16) + ($match[2] << 8) + $match[3];
}

/** Preserve the exact legacy bytes and trust bit unless every gate succeeds. */
function pmssRutorrentRpcForward(string $body)
{
    $data = $body;
    $trusted = false;
    try {
        $account = function_exists('posix_getpwuid') && function_exists('posix_geteuid')
            ? posix_getpwuid(posix_geteuid()) : false;
        if (is_array($account) && pmssRutorrentRpcSender($_SERVER, $_COOKIE, $account['name'])
            && pmssRutorrentRpcVersion() >= 0x1000 && class_exists('DOMDocument')) {
            // Partial delivery must behave like a missing helper, including on old builds.
            foreach (['pmssRpcXml.php', 'pmssRpcPolicy.php', 'pmssRpcLoad.php'] as $file) {
                if (!is_file(__DIR__.'/'.$file)) throw new RuntimeException('RPC helper unavailable');
                require_once __DIR__.'/'.$file;
            }
            $prepared = pmssRutorrentRpcTrustedBody($body, $account['dir']);
            if (is_string($prepared)) {
                $data = $prepared;
                $trusted = true;
            }
        }
    } catch (Throwable $error) {
        // Parser/version doubts never promote a request; the class name alone is logged, never data.
        error_log('pmss rpc forward: '.get_class($error));
    }
    return rXMLRPCRequest::send($data, $trusted);
}
