<?php
/**
 * Helpers for per-user maintenance during update-step2.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/runtime/commands.php';
require_once __DIR__.'/../user/log.php';
require_once __DIR__.'/../torrentClients/postSetup.php';
pmssRequireRelativeFiles(__DIR__, [
    'users/filesystem.php', 'users/webRoot.php', 'users/webRootReconcile.php',
    'users/rutorrent.php', 'users/rutorrentRpcCompatibility.php', 'users/context.php', 'users/http.php', 'users/permissions.php',
    '../user/directories.php', '../user/delugeManagedConfig.php', '../user/qbittorrent.php', '../user/qbittorrentWebUiAuth.php',
    '../rtorrentConfig.php',
]);

function pmssUserEnvironmentHandlers(): array { return ['pmssUserConfigureHttp', 'pmssUserApplySkeletonFiles', 'pmssUserUpdateThemes', 'pmssUserUpgradeRutorrent', 'pmssUserMaintainRutorrentPhpCompatibility', 'pmssUserEnsurePlugins', 'pmssUserRefreshPermissions']; }

/**
 * Refresh a single user's web root and environment.
 *
 * The second parameter carries the current ruTorrent index checksum so helpers
 * can detect when per-user assets are stale. Keep this function narrow—if more
 * inputs are ever needed, refactor the per-user flow instead of growing the
 * signature or adding generic option bags.
 *
 * @param string|null $reason Short predicate slug explaining a false result.
 */
function pmssUpdateUserEnvironment(string $user, string $rutorrentIndexSha = '', ?string &$reason = null): bool
{
    $reason = null;
    $webRootCtx = pmssBuildUserWebRootContext($user, $rutorrentIndexSha, $reason);
    if ($webRootCtx === null) {
        return false;
    }
    if (!pmssUserReconcileWebRoot($webRootCtx, null, true)) {
        $reason = 'web-root-reconcile-failed';
        return false;
    }

    $ctx = pmssBuildUserContext($user, $rutorrentIndexSha, $reason);
    if ($ctx === null) {
        return false;
    }

    echo "***** Updating user {$user}\n";
    logmsg("Updating user {$user}");

    foreach (pmssUserEnvironmentHandlers() as $handler) {
        $handler($ctx);
    }

    if (!pmssUserMigrateRutorrentCompression($ctx)) {
        $reason = 'rutorrent-compression-delivery-failed';
        return false;
    }

    // Recreate already calls this pass after home handback (ADR 0089).
    pmssTorrentClientsPostSetupConverge($user, '/home/'.$user);

    if (!pmssUserMediaStackPanelDeliveryCheck($ctx)) {
        $reason = 'media-stack-panel-delivery-failed';
        return false;
    }

    return true;
}
