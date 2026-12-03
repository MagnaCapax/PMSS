<?php
/** Activate a legacy rTorrent rebuild and verify it before clearing failure evidence. @license GPL-3.0-only */

/** Preserve process retirement, template refresh and final verification order (GH #662). */
function pmssRtorrentBuildActivate(): void
{
    echo "**** Killing all running rtorrent processes\n";
    // Legacy comm/command forms remain separate; pkill's no-match status is benign.
    runStep('Killing rtorrent processes', 'pkill -9 -x rtorrent || [ "$?" -eq 1 ]');
    runStep('Killing rtorrent main processes', 'pkill -9 -x "rtorrent main" || [ "$?" -eq 1 ]');
    runStep('Killing rtorrent binary processes', 'pkill -9 -f "^/usr/local/bin/rtorrent([[:space:]]|$)" || [ "$?" -eq 1 ]');

    if (file_exists('/etc/seedbox/config/template.rtorrent.rc')) {
        echo "**** Updating local .rtorrent.rc template\n";
        $localRtorrentRcTemplate = file_get_contents('/etc/seedbox/config/template.rtorrent.rc');
        if (!is_string($localRtorrentRcTemplate) || $localRtorrentRcTemplate === '') {
            echo "**** Skipping template update (failed to read template)\n";
        } else {
            file_put_contents('/etc/seedbox/config/template.rtorrent.rc',
                pmssRtorrentNormalizeLegacyTemplate($localRtorrentRcTemplate));
        }
    }

    // runStep does not abort a failed build; a fresh binary must still load and run.
    if (!is_file('/usr/local/bin/rtorrent')
        || !pmssAppVersionProbeSucceeded('/usr/local/bin/rtorrent -h >/dev/null 2>&1')) {
        logmsg('[ERR] rtorrent rebuild FAILED verification: /usr/local/bin/rtorrent does not load/run after build '
            .'(check `ldd /usr/local/bin/rtorrent` for missing libtorrent.so/libcppunit). rTorrent is DOWN on this host. See GH #662.');
        pmssRtorrentMarkBuildFailure('post-build-verify-failed');
    } else {
        // Clear the build-failure marker only after verifying the binary.
        if (is_file('/var/log/pmss/rtorrent-build-failed')) @unlink('/var/log/pmss/rtorrent-build-failed');
        echo "*** Update done - rtorrent instances will restart within minute\n";
    }
}
