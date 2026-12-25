<?php
/** Shared home-file delivery inventory and panel-wrapper tail. @license GPL-3.0-only */

/**
 * Return home files in updater order, selecting the tail delivered after panel helpers.
 * Transfers protect the same entries while retaining their historical exclusion order.
 * The support dependencies precede bin/support; the home panel wrapper follows www/scriptsInc.php.
 *
 * @return string[] Skeleton-relative managed paths.
 */
function pmssUserSkeletonHomeFiles(bool $afterPanel = false): array
{
    if ($afterPanel) return ['.scriptsInc.php', 'radarr-sonarr.txt'];
    return [
        '.rtorrentExecute.php', '.rtorrentRestart.php', '.rtorrentThrottleInit.php', '.bashrc',
        'install-media-stack.sh', 'bin/mediaStackProwlarr.sh', 'bin/mediaStackRadarr.sh', 'bin/mediaStackLinks.sh', 'install-ai-tools.sh',
        'bin/docker-install-lsio', 'bin/dockerInstallLsio.php', 'bin/dockerInstallLsioTorrent.php',
        'bin/dockerLsioSeed.php', 'bin/dockerLsioSeedHttp.php', 'bin/docker-install-wireguard.sh',
        'bin/wordpress/compose.yaml', 'bin/wordpress/nginx.conf', 'bin/wordpress/bootstrap.php',
        'bin/wordpress/runtime.sh', 'bin/wordpress/install.sh',
        'bin/docker-reclaim-ownership', 'bin/pmssOpenClawProvider.php', 'bin/pmssOpenClawKokkoArchive.php',
        'bin/pmssOpenClawKokko.php', 'bin/install-openclaw', 'bin/install-hermes', 'bin/pmssHermesCli.php',
        'bin/pmssAccountAgent.php', 'bin/pmssHermesRuntime.php', 'bin/pmssHermesRelay.php',
        'bin/pmssHermesInstall.php', 'bin/pikkumiesHermesUi.php', 'bin/pikkumiesHermesAuth.php',
        'bin/pikkumiesHermesRuntime.php', 'bin/install-pikkumies.sh', 'bin/linuxserverInstall.sh',
        // Deliver the complete local dependency set before switching the wrapper.
        'bin/pmssSupport/localFilesystem.php', 'bin/pmssSupport/localRead.php', 'bin/pmssSupport/localPath.php',
        'bin/pmssSupport/localProcess.php', 'bin/pmssSupport/localValue.php', 'bin/pmssSupport/identity.php',
        'bin/pmssSupport/collect.php', 'bin/pmssSupport/stream.php', 'bin/pmssSupport/config.php',
        'bin/pmssSupport/envelope.php', 'bin/pmssSupport/sendmail.php', 'bin/pmssSupport/smtp.php',
        'bin/pmssSupport/diagnostics.php', 'bin/pmssSupport/mail.php', 'bin/pmssSupport/request.php',
        'bin/pmssSupport/supportCommand.php', 'bin/support', 'bin/createWebPublicCerts', 'bin/userShowLimits',
    ];
}
