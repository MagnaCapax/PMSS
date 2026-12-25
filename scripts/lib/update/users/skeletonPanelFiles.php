<?php
/** Ordered panel delivery inventory, including its home wrapper. @license GPL-3.0-only */
require_once dirname(__DIR__, 2).'/user/skeletonHomeFiles.php';
require_once __DIR__.'/panelFiles.php';

/** @return string[] Deliver dependencies before the panel entrypoints that require them. */
function pmssUserSkeletonPanelFiles(): array
{
    // The split panel helpers require the catalog as soon as they arrive.
    return array_merge(['www/toggleAppCatalog.php'], pmssUserPanelHelperFiles('www/'),
        ['www/scriptsInc.php', 'www/rutorrentSchedulerIgnore.php', 'www/rutorrentHistoryNotify.php'], pmssUserSkeletonHomeFiles(true), [
        'www/console.php', 'www/pikkumiesSocket.php', 'www/pikkumiesOpen.php', 'www/pikkumiesPanel.php', 'www/pikkumiesBar.html',
        'www/apps.php', 'www/configureWordPress.php', 'www/configure.php', 'www/configureFileWrite.php', 'www/configureSettings.php',
        'www/configureAppOwnerSettings.php', 'www/hermesAgent.php', 'www/hermesLogin.php',
        'www/configureTorrentClientsProcess.php', 'www/configureTorrentClientsStart.php',
        'www/configureTorrentClients.php', 'www/configureTorrentClientsCard.php',
        'www/configureTorrentClientsOther.php', 'www/configureTorrentClientsRc.php',
        'www/configureTorrentClientsSwitch.php', 'www/configureTorrentClientsVersion.php',
        'www/appsLsioCatalog.php', 'www/appsRuntime.php', 'www/deluge.php', 'www/error-503.html',
        'www/filemanager.php', 'www/info.php', 'www/index.php', 'www/jquery.min.js', 'www/jquery.tabs.css',
        'www/mediaStack.php', 'www/mediaStackRecoveryCommand.php', 'www/openvpn-config.tgz',
        'www/panelSessionStore.php', 'www/panelSessionAuth.php', 'www/panelSessionPage.php',
        'www/panelSession.php', 'www/panelSessionLogin.php', 'www/panelSessionLogout.php', 'www/pmssTabs.js',
        'www/qbittorrent.php', 'www/qbittorrentPasswordRequired.php', 'www/qbittorrentWebUi.php',
        'www/qbittorrentConfig.php', 'www/qbittorrentRestore.php', 'www/qbittorrentStoppedConfig.php',
        'www/qbittorrentAccountProcess.php', 'www/qbittorrentLegacyKeys.php', 'www/qbittorrentSocket.php',
        'www/qbittorrentBuild.php', 'www/qbittorrentBuildProbe.php', 'www/fileReadVerified.php',
        'www/qbittorrentThrottle.php', 'www/qbittorrentThrottleStopped.php', 'www/qbittorrentThrottleStart.php',
        'www/qbittorrentRefusal.php', 'www/qbittorrentResolverLaunch.php', 'www/qbittorrentStart.php',
        'www/qbittorrentPassword.php', 'www/torrentClientsResolve.php', 'www/transmission.php',
        'www/transmissionLaunch.php', 'www/slskd.php', 'www/copyparty.php', 'www/toggleApp.php',
        'www/toggleAppRuntime.php', 'www/rclone.php', 'www/rtorrentRestart.php', 'www/lighttpdRestart.php',
        'www/rutorrent/js/content.js', 'www/screen.css', 'www/statsCgroup.php', 'www/statsServer.php',
        'www/statsMemoryRender.php', 'www/statsLiveModel.php', 'www/statsLiveVisual.php', 'www/stats.php',
        'www/statsAccountResourcesState.php', 'www/statsAccountResourcesModel.php',
        'www/statsAccountResources.php', 'www/statsState.php', 'www/statsStatus.php', 'www/statsTraffic.php',
        'www/statsResourceModel.php', 'www/statsResourceRender.php', 'www/statsCharts.php',
        'www/statsHelpers.php', 'www/statsLive.php', 'www/rutorrent/php/settings.php',
        'www/rutorrent/plugins/theme/conf.php',
        // The two RPC doors call this helper set for external clients; it arrives before the door edits.
        'www/rutorrent/php/pmssRpcForward.php', 'www/rutorrent/php/pmssRpcXml.php',
        'www/rutorrent/php/pmssRpcPolicy.php', 'www/rutorrent/php/pmssRpcLoad.php',
        // Add-torrent reply and directory picker pages: whole-file refresh for existing accounts, like the files above.
        'www/rutorrent/php/addtorrent.php', 'www/rutorrent/plugins/_getdir/getdirs.php',
        'www/rutorrent/plugins/_getdir/getfiles.php',
        // The erasedata worker requires its list guard and its shared-file matcher, so those arrive first.
        'www/rutorrent/plugins/erasedata/listGuard.php', 'www/rutorrent/plugins/erasedata/shared.php',
        'www/rutorrent/plugins/erasedata/update.php', 'www/rutorrent/plugins/erasedata/fin.sh',
        'www/rutorrent/plugins/erasedata/action.php',
        // Country flags: Debian 12 lost the php-geoip extension; deliver the reader to existing accounts.
        'www/rutorrent/plugins/geoip/geoipdat.php', 'www/rutorrent/plugins/geoip/init.php',
        'www/rutorrent/plugins/geoip/lookup.php', 'www/welcome.php', 'www/welcomeAnnouncements.php',
        'www/userTrafficLimit.php', 'www/webCgroupMemorySource.php', 'www/webCgroupMemoryPolicy.php',
        'www/webCgroupMemoryRead.php', 'www/welcomeMemory.php', 'www/webCgroupMemoryStatus.php',
        'www/storageHealthRaidDisplay.php', 'www/storageHealthRaid.php', 'www/storageHealthPressure.php',
        'www/storageHealthDisplay.php', 'www/storageHealthNotice.php', 'www/readLimitNotice.php',
        'www/welcomeMessage.php', 'www/userMediaStackPanel.php', 'www/userOpenClaw.php', 'www/userPasswords.php',
    ]);
}
