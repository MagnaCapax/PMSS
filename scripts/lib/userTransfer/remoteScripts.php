<?php
/** Transfer payload facade and private scratch layout, payloads and lifetime. @license GPL-3.0-only */

require_once __DIR__.'/receiverNamespace.php';
require_once __DIR__.'/sshScripts.php';
require_once __DIR__.'/rsyncScripts.php';
require_once __DIR__.'/dockerScripts.php';

function pmssUserTransferScratchPaths(string $scratchRoot): array
{
    $scratchRoot = rtrim($scratchRoot, '/');
    return [
        'expect' => $scratchRoot.'/transfer.expect', 'authProbe' => $scratchRoot.'/auth-probe.sh',
        'identityProbe' => $scratchRoot.'/identity-probe.sh', 'namespaceProbe' => $scratchRoot.'/namespace-probe.sh',
        'newestProbe' => $scratchRoot.'/newest-probe.sh',
        'restoreScan' => $scratchRoot.'/restore-scan', 'restoreList' => $scratchRoot.'/restore-list',
        'restoreScript' => $scratchRoot.'/rsync-restore.sh',
        'mainScript' => $scratchRoot.'/rsync-main.sh', 'finalScript' => $scratchRoot.'/rsync-final.sh',
        'remoteSizeScript' => $scratchRoot.'/remote-size.sh', 'qbittorrentProbeScript' => $scratchRoot.'/qbittorrent-categories.sh',
        'dockerQuiesceScript' => $scratchRoot.'/docker-quiesce.sh', 'dockerIds' => $scratchRoot.'/docker-ids',
        'dockerStartScript' => $scratchRoot.'/docker-start.sh',
        'sourceHoldScript' => $scratchRoot.'/eternal-hold.sh', 'sourceReleaseScript' => $scratchRoot.'/eternal-release.sh',
        'qbittorrentConfig' => $scratchRoot.'/qBittorrent.conf',
        'qbittorrentCategories' => $scratchRoot.'/categories.json',
    ];
}

/** Build scratch script payloads keyed to pmssUserTransferScratchPaths(). */
function pmssUserTransferScratchPayloads(array $cfg, array $paths = []): array
{
    $paths = $paths ?: pmssUserTransferScratchPaths('/root/pmss-userTransfer-<generated>');
    return [
        'expect' => pmssUserTransferBuildExpectWrapper()."\n",
        'authProbe' => pmssUserTransferBuildAuthProbe($cfg),
        'identityProbe' => pmssUserTransferBuildIdentityProbe($cfg),
        'namespaceProbe' => pmssUserTransferBuildNamespaceProbe($cfg),
        'mainScript' => pmssUserTransferBuildRsyncMain($cfg),
        'finalScript' => pmssUserTransferBuildRsyncFinal($cfg),
        'remoteSizeScript' => pmssUserTransferBuildRemoteSizeProbe($cfg),
        'qbittorrentProbeScript' => pmssUserTransferBuildQbittorrentCategoryProbe($cfg, $paths['qbittorrentConfig'], $paths['qbittorrentCategories']),
        'dockerQuiesceScript' => pmssUserTransferBuildDockerQuiesce($cfg, $paths['dockerIds']),
    ];
}

/** Create the private scratch root before publishing generated scripts. */
function pmssUserTransferCreateScratchRoot(): string
{
    try {
        $token = bin2hex(random_bytes(12));
    } catch (Throwable $e) {
        $token = sha1(microtime(true).'-'.mt_rand());
    }
    $scratch = '/root/pmss-userTransfer-'.$token;
    if (!pmssDirEnsureExists($scratch, 0700)) {
        throw new RuntimeException('Failed to create scratch directory: '.$scratch, 1);
    }
    @chmod($scratch, 0700);
    return $scratch;
}

/**
 * Check generated cleanup targets before unlinking them.
 */
function pmssUserTransferScratchPathIsInsideRoot(string $path, string $scratch): bool
{
    $path = pmssUserTransferScratchPathNormalize($path);
    $scratch = pmssUserTransferScratchPathNormalize($scratch);
    return $path !== null && $scratch !== null && $scratch !== '/'
        && strpos($path.'/', rtrim($scratch, '/').'/') === 0;
}

/**
 * Normalize absolute scratch paths without resolving symlink targets.
 */
function pmssUserTransferScratchPathNormalize(string $path): ?string
{
    if ($path === '' || $path[0] !== '/' || strpos($path, "\0") !== false) {
        return null;
    }

    // Components are strings: filter empty/current-directory entries without mutable traversal state.
    $parts = array_diff(explode('/', $path), ['', '.']);
    return in_array('..', $parts, true) ? null : '/'.implode('/', $parts);
}

function pmssUserTransferScratchCleanup(string $scratch, array $scratchPaths): void
{
    foreach ($scratchPaths as $path) {
        if (!is_string($path) || !pmssUserTransferScratchPathIsInsideRoot($path, $scratch)) {
            logMessage('[WARN] Skipping unsafe user transfer scratch cleanup path');
            continue;
        }
        if (file_exists($path)) {
            @unlink($path);
        }
    }
    if (pmssUserTransferScratchPathIsInsideRoot($scratch, $scratch) && is_dir($scratch)) {
        @rmdir($scratch);
    }
}
