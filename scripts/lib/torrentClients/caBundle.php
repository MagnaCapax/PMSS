<?php
/** Provide the Debian trust bundle at the compiled-in path used by static clients. */

/** Create only a missing CA link beneath trusted directories; never replace host policy. */
function pmssTorrentClientsCaBundleEnsure(): void
{
    $bundle = '/etc/ssl/certs/ca-certificates.crt';
    $link = '/etc/ssl/cert.pem';
    foreach (['/etc/ssl' => 0040000, '/etc/ssl/certs' => 0040000, $bundle => 0100000] as $path => $type) {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        // Inspect the entries themselves: a symlink must not certify its target.
        if ($stat === false || ($stat['mode'] & 0170000) !== $type
            || $stat['uid'] !== 0 || ($stat['mode'] & 0022) !== 0) {
            error_log('[WARN] torrent client CA bundle link skipped: unsafe or missing '.$path);
            return;
        }
    }

    clearstatcache(true, $link);
    if (@lstat($link) !== false) {
        error_log('[WARN] torrent client CA bundle link skipped: '.$link.' is occupied');
        return;
    }
    if (getenv('PMSS_DRY_RUN') === '1') {
        error_log('[DRY RUN] Would link '.$link.' to '.$bundle);
        return;
    }
    // symlink() refuses an existing name, including one created after the check.
    if (!@symlink($bundle, $link)) {
        error_log('[WARN] torrent client CA bundle link creation failed');
    }
}
