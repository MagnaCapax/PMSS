<?php
/** rTorrent build dependency preflight and persistent failure evidence. @license GPL-3.0-only */

/** libtorrent's configure requires libcrypto.pc; an absent prerequisite must never authorize cleanup. */
function pmssRtorrentBuildPrereqsPresent(): bool
{
    $out = [];
    $rc = 1;
    @exec('pkg-config --exists libcrypto 2>/dev/null', $out, $rc);
    return $rc === 0;
}

/** Persist a queryable marker so a silent build failure becomes fleet-detectable. */
function pmssRtorrentMarkBuildFailure(string $reason): void
{
    @file_put_contents('/var/log/pmss/rtorrent-build-failed', pmssLogFormatTimestampedLine($reason, 'c', ' '), FILE_APPEND);
}

/** Install dependencies without releasing the deliberate PECL-ssh2 libssl3 hold (GH #436/#585/#662). */
function pmssRtorrentBuildPrerequisitesEnsure(): bool
{
    // Match libssl-dev to installed libssl3 before trying the unpinned/legacy fallback.
    // A newer default candidate can conflict with the hold after a Debian 11->12 upgrade.
    runCommand(aptCmd('install -y libudns0 libudns-dev libcppunit-dev'));
    $libssl3Ver = trim((string) @shell_exec('dpkg-query -W -f='.escapeshellarg('${Version}').' libssl3 2>/dev/null'));
    if ($libssl3Ver !== '' && preg_match('/^[0-9][A-Za-z0-9.+:~-]*$/', $libssl3Ver) === 1) {
        runCommand(aptCmd('install -y libssl-dev='.$libssl3Ver));
    }
    if (!pmssRtorrentBuildPrereqsPresent()) runCommand(aptCmd('install -y libssl-dev'));
    if (pmssRtorrentBuildPrereqsPresent()) return true;

    // Fail before removing existing libraries; never release the hold to make this build succeed.
    logmsg('[ERR] rtorrent rebuild BLOCKED: pkg-config libcrypto missing — version-matched '
        .'libssl-dev (=installed libssl3 '.$libssl3Ver.') is unavailable in the repo. Not wiping existing '
        .'libtorrent libraries; rtorrent left as-is. Do NOT release the PECL-ssh2 libssl3 hold; instead make '
        .'the matching libssl-dev available, then re-run update. See GH #662.');
    pmssRtorrentMarkBuildFailure('libcrypto-prereq-missing');
    return false;
}
