<?php
/** Lock the updater's delivery manifest and transfer exclusion order by executing both projections. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/users/skeletonPanelFiles.php';
require_once dirname(__DIR__, 2).'/userTransfer/rsyncScripts.php';

class SkeletonManifestContractTest extends TestCase
{
    /** Every dependency and wrapper retains its position in the existing update sequence. */
    public function testUpdaterKeepsTheCompleteDeliveryOrder(): void
    {
        $this->assertSame(preg_split('/\s+/', trim(<<<'FILES'
.rtorrentExecute.php .rtorrentRestart.php .rtorrentThrottleInit.php .bashrc install-media-stack.sh
bin/mediaStackProwlarr.sh bin/mediaStackRadarr.sh bin/mediaStackLinks.sh install-ai-tools.sh bin/docker-install-lsio
bin/dockerInstallLsio.php bin/dockerInstallLsioTorrent.php bin/dockerLsioSeed.php bin/dockerLsioSeedHttp.php
bin/docker-install-wireguard.sh bin/wordpress/compose.yaml bin/wordpress/nginx.conf bin/wordpress/bootstrap.php
bin/wordpress/runtime.sh bin/wordpress/install.sh bin/docker-reclaim-ownership bin/pmssOpenClawProvider.php
bin/pmssOpenClawKokkoArchive.php bin/pmssOpenClawKokko.php bin/install-openclaw bin/install-hermes
bin/pmssHermesCli.php bin/pmssAccountAgent.php bin/pmssHermesRuntime.php bin/pmssHermesRelay.php
bin/pmssHermesInstall.php bin/pikkumiesHermesUi.php bin/pikkumiesHermesAuth.php bin/pikkumiesHermesRuntime.php
bin/install-pikkumies.sh bin/linuxserverInstall.sh bin/pmssSupport/localFilesystem.php
bin/pmssSupport/localRead.php bin/pmssSupport/localPath.php bin/pmssSupport/localProcess.php
bin/pmssSupport/localValue.php bin/pmssSupport/identity.php bin/pmssSupport/collect.php bin/pmssSupport/stream.php
bin/pmssSupport/config.php bin/pmssSupport/envelope.php bin/pmssSupport/sendmail.php bin/pmssSupport/smtp.php
bin/pmssSupport/diagnostics.php bin/pmssSupport/mail.php bin/pmssSupport/request.php
bin/pmssSupport/supportCommand.php bin/support bin/createWebPublicCerts bin/userShowLimits www/toggleAppCatalog.php
www/scriptsIncFormat.php www/scriptsIncFiles.php www/scriptsIncFrontend.php www/scriptsIncBonus.php
www/scriptsIncCgroup.php www/scriptsIncBackup.php www/scriptsIncRestoreTar.php www/scriptsIncRestore.php
www/scriptsIncAppProcess.php www/scriptsIncAppsHtml.php www/scriptsIncAppsStatus.php www/scriptsIncActionJs.php
www/scriptsInc.php www/rutorrentSchedulerIgnore.php www/rutorrentHistoryNotify.php .scriptsInc.php radarr-sonarr.txt www/console.php www/pikkumiesSocket.php www/pikkumiesOpen.php www/pikkumiesPanel.php
www/pikkumiesBar.html www/apps.php www/configureWordPress.php www/configure.php www/configureFileWrite.php www/configureSettings.php
www/configureAppOwnerSettings.php www/hermesAgent.php www/hermesLogin.php www/configureTorrentClientsProcess.php
www/configureTorrentClientsStart.php www/configureTorrentClients.php www/configureTorrentClientsCard.php
www/configureTorrentClientsOther.php www/configureTorrentClientsRc.php www/configureTorrentClientsSwitch.php
www/configureTorrentClientsVersion.php www/appsLsioCatalog.php www/appsRuntime.php www/deluge.php
www/error-503.html www/filemanager.php www/info.php www/index.php www/jquery.min.js www/jquery.tabs.css
www/mediaStack.php www/mediaStackRecoveryCommand.php www/openvpn-config.tgz www/panelSessionStore.php
www/panelSessionAuth.php www/panelSessionPage.php www/panelSession.php www/panelSessionLogin.php
www/panelSessionLogout.php www/pmssTabs.js www/qbittorrent.php www/qbittorrentPasswordRequired.php
www/qbittorrentWebUi.php www/qbittorrentConfig.php www/qbittorrentRestore.php www/qbittorrentStoppedConfig.php
www/qbittorrentAccountProcess.php www/qbittorrentLegacyKeys.php www/qbittorrentSocket.php www/qbittorrentBuild.php
www/qbittorrentBuildProbe.php www/fileReadVerified.php www/qbittorrentThrottle.php
www/qbittorrentThrottleStopped.php www/qbittorrentThrottleStart.php www/qbittorrentRefusal.php
www/qbittorrentResolverLaunch.php www/qbittorrentStart.php www/qbittorrentPassword.php
www/torrentClientsResolve.php www/transmission.php www/transmissionLaunch.php www/slskd.php www/copyparty.php
www/toggleApp.php www/toggleAppRuntime.php www/rclone.php www/rtorrentRestart.php www/lighttpdRestart.php
www/rutorrent/js/content.js www/screen.css www/statsCgroup.php www/statsServer.php www/statsMemoryRender.php
www/statsLiveModel.php www/statsLiveVisual.php www/stats.php www/statsAccountResourcesState.php
www/statsAccountResourcesModel.php www/statsAccountResources.php www/statsState.php www/statsStatus.php
www/statsTraffic.php www/statsResourceModel.php www/statsResourceRender.php www/statsCharts.php
www/statsHelpers.php www/statsLive.php www/rutorrent/php/settings.php www/rutorrent/plugins/theme/conf.php
www/rutorrent/php/pmssRpcForward.php www/rutorrent/php/pmssRpcXml.php www/rutorrent/php/pmssRpcPolicy.php
www/rutorrent/php/pmssRpcLoad.php
www/rutorrent/php/addtorrent.php www/rutorrent/plugins/_getdir/getdirs.php www/rutorrent/plugins/_getdir/getfiles.php
www/rutorrent/plugins/erasedata/listGuard.php www/rutorrent/plugins/erasedata/shared.php
www/rutorrent/plugins/erasedata/update.php www/rutorrent/plugins/erasedata/fin.sh
www/rutorrent/plugins/erasedata/action.php www/rutorrent/plugins/geoip/geoipdat.php
www/rutorrent/plugins/geoip/init.php www/rutorrent/plugins/geoip/lookup.php www/welcome.php
www/welcomeAnnouncements.php www/userTrafficLimit.php www/webCgroupMemorySource.php www/webCgroupMemoryPolicy.php
www/webCgroupMemoryRead.php www/welcomeMemory.php www/webCgroupMemoryStatus.php www/storageHealthRaidDisplay.php
www/storageHealthRaid.php www/storageHealthPressure.php www/storageHealthDisplay.php www/storageHealthNotice.php
www/readLimitNotice.php www/welcomeMessage.php www/userMediaStackPanel.php www/userOpenClaw.php
www/userPasswords.php
FILES
        )), array_merge(\pmssUserSkeletonHomeFiles(), \pmssUserSkeletonPanelFiles()));
    }

    /** The same paths keep their historical root/bin/support ordering in rsync exclusions. */
    public function testTransferKeepsTheCompleteExclusionOrder(): void
    {
        $this->assertSame(preg_split('/\s+/', trim(<<<'FILES'
.rtorrentExecute.php .rtorrentRestart.php .rtorrentThrottleInit.php .bashrc install-media-stack.sh
install-ai-tools.sh .scriptsInc.php radarr-sonarr.txt bin/mediaStackProwlarr.sh bin/mediaStackRadarr.sh bin/mediaStackLinks.sh
bin/docker-install-lsio bin/dockerInstallLsio.php bin/dockerInstallLsioTorrent.php bin/dockerLsioSeed.php
bin/dockerLsioSeedHttp.php bin/docker-install-wireguard.sh bin/wordpress/compose.yaml bin/wordpress/nginx.conf
bin/wordpress/bootstrap.php bin/wordpress/runtime.sh bin/wordpress/install.sh bin/docker-reclaim-ownership
bin/pmssOpenClawProvider.php bin/pmssOpenClawKokkoArchive.php bin/pmssOpenClawKokko.php bin/install-openclaw
bin/install-hermes bin/pmssHermesCli.php bin/pmssAccountAgent.php bin/pmssHermesRuntime.php bin/pmssHermesRelay.php
bin/pmssHermesInstall.php bin/pikkumiesHermesUi.php bin/pikkumiesHermesAuth.php bin/pikkumiesHermesRuntime.php
bin/install-pikkumies.sh bin/linuxserverInstall.sh bin/support bin/createWebPublicCerts bin/userShowLimits
bin/pmssSupport/localFilesystem.php bin/pmssSupport/localRead.php bin/pmssSupport/localPath.php
bin/pmssSupport/localProcess.php bin/pmssSupport/localValue.php bin/pmssSupport/identity.php
bin/pmssSupport/collect.php bin/pmssSupport/stream.php bin/pmssSupport/config.php bin/pmssSupport/envelope.php
bin/pmssSupport/sendmail.php bin/pmssSupport/smtp.php bin/pmssSupport/diagnostics.php bin/pmssSupport/mail.php
bin/pmssSupport/request.php bin/pmssSupport/supportCommand.php
FILES
        )), \pmssUserTransferTargetOwnedHomeFiles());
    }
}
