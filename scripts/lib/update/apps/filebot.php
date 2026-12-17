<?php
/**
 * Update app installer: filebot.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */
// Install FileBot from a pinned package when the expected version is missing.

require_once __DIR__.'/remoteBinary.php';
require_once __DIR__.'/../packageState.php';

$filebotPath = '/usr/bin/filebot';
// The pinned package; its checksum below belongs to it, and the version follows from its name.
$filebotUrl = 'https://pulsedmedia.com/remote/pkg/FileBot_4.9.4_amd64.deb';
$filebotVersion = preg_match('/_([0-9.]+)_amd64\.deb$/', $filebotUrl, $filebotMatch) === 1 ? $filebotMatch[1] : '';
// The package database knows the version, so a deb-installed FileBot is never run to ask (its
// /usr/bin symlink into /usr/share fails the probe trust checks by design).
$filebotState = pmssPinnedRemoteDebState(pmssPackageStatus('filebot'), pmssPackageVersion('filebot'), $filebotVersion);
// Not installed through dpkg: keep the guarded binary probe and stale-binary removal.
if ($filebotState === 'current'
    || ($filebotState === 'legacy' && !pmssPinnedRemoteBinaryPrepareInstall($filebotPath, [escapeshellarg($filebotPath).' -version 2>/dev/null'], '/'.preg_quote($filebotVersion, '/').' \(r8736\)/', 'FileBot'))) {
    return;
}
// A deb installed at another version is upgraded in place by dpkg; no symlink is unlinked.
pmssInstallPinnedRemoteDebPackage(
    'FileBot '.$filebotVersion,
    $filebotUrl,
    '30d1483a6ec3e24df6f518b6f82e4115140be010026e554c15be9a75b47783cc'
);
