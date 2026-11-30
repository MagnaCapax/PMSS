<?php
/** Account execution and staged skeleton transfer for ruTorrent maintenance.
 * @license GPL-3.0-only
 * @author PMSS Team
 */

/** Keep account file work in the user-step profiler under that account. */
function pmssRutorrentAccountStep(string $user, string $home, string $label, string $command): int
{
    $account = pmssAccountPathIdentity($user, $home);
    if (is_array($account) && @posix_geteuid() === $account['uid']) {
        return pmssAccountPathRun($user, $home, [$home.'/.pmss-rutorrent-check'], $command) ? 0 : 1;
    }
    return runUserStep($user, $label, pmssBuildUserShellCommand($user, $command, '/bin/sh'));
}

/** Make root-only skeleton content readable for one account-side extraction. */
function pmssRutorrentInstallSkeletonTree(string $user, string $home, string $source, string $destination, string $label): bool
{
    if (!pmssPathTargetIsSafe($source, true) || !is_dir($destination)
        || !pmssPathWithinResolvedRoot($destination.'/.pmss-check', $home)) return false;
    $account = pmssAccountPathIdentity($user, $home);
    if (!is_array($account)) return false;
    if (@posix_geteuid() === $account['uid']) {
        return pmssAccountPathRun($user, $home, [$destination.'/'.basename($source)],
            'cp -R -- '.escapeshellarg($source).' '.escapeshellarg($destination));
    }
    $context = pmssRootStageContext($destination.'/'.basename($source));
    if ($context === null || $context[1] !== $home || $context[2] !== $user) return false;
    $stage = $context[0].'/.pmss-skel-source-'.bin2hex(random_bytes(12));
    if (!@mkdir($stage, 0700)) return false;
    $archive = $stage.'/source.tar';
    try {
        $sourceCommand = 'umask 077; tar -C '.escapeshellarg(dirname($source))
            .' -cf '.escapeshellarg($archive).' -- '.escapeshellarg(basename($source));
        if (runStep("[user:{$user}] Preparing {$label}", $sourceCommand) !== 0
            || !is_file($archive) || !@chgrp($archive, $account['gid']) || !@chmod($archive, 0640)
            || !@chgrp($stage, $account['gid']) || !@chmod($stage, 0750)) return false;
        $extract = 'tar --no-same-owner --no-same-permissions -xf '.escapeshellarg($archive)
            .' -C '.escapeshellarg($destination);
        return pmssRutorrentAccountStep($user, $home, $label, $extract) === 0;
    } finally {
        @unlink($archive);
        @rmdir($stage);
    }
}
