<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/user/homeOwnerScanPolicy.php';

/** Allowlist derivation, its drift tripwires and the classification rule; no host path is read or written. */
class HomeOwnerScanPolicyTest extends TestCase
{
    /** Every call that gives a managed file the literal owner root, with what it writes (ADR 0359). */
    private const ROOT_OWNER_WRITERS = [
        'util/writeHomeMarker.php' => [1, 'home markers: homeMarkerRegistry'],
        'util/writePlanDisplay.php' => [1, 'resource split display copy: residual'],
        'lib/lighttpd/userConfigApply.php' => [1, 'home .lighttpd.conf: permissionsPolicy'],
        'lib/lighttpd/userFileSerialized.php' => [1, 'home traffic and resource data: permissionsPolicy, residual'],
        'lib/user/integerSetting.php' => [1, 'home root-owned integer settings: registry, residual'],
        'lib/welcomeMessage.php' => [1, 'home .config/welcome-message.html: residual'],
        'lib/lighttpd/userFileWrite.php' => [1, 'default for a managed account path: callers above'],
        'lib/lighttpd/userFileReplace.php' => [1, 'helper: callers above'],
        'lib/lighttpd/userFileMetadata.php' => [1, 'helper: callers above'],
        'lib/resources/log.php' => [1, 'root log appender: /var/log/pmss, not a home'],
        'lib/quotaSnapshot.php' => [1, 'refresh stamp kept off /home'],
        'cron/liveStatsLog.php' => [1, '/var/lib/pmss/live'],
        'lib/motd/Generator.php' => [2, '/etc and /run'],
        'lib/nginxConfig/userConfigsGenerate.php' => [1, '/etc/nginx/users'],
        'lib/user/usageAlerts.php' => [1, '/var/lib/pmss/usageAlerts'],
        'lib/update/apps/pikkumiesAgentboard.php' => [1, '/etc/seedbox/config'],
        'lib/user/homeOwnerScanStateWrite.php' => [3, '/var/lib/pmss/ownership-scan'],
    ];

    /** Writer calls that reach a root owner with no literal 'root' on the line; in a home they publish through the root stage (#1362). */
    private const ROOT_STAGE_WRITERS = [
        'lib/resources/oomStatus.php' => [1, 'home .oomKillStatus: residual'],
        'lib/cgroup/readLimitStatus.php' => [1, 'home .readLimit: residual'],
        'lib/user/userConfigStore.php' => [2, 'home .config/pmss-user.json: residual; /etc/seedbox/config/users'],
        'lib/userSystemdWatchdog.php' => [1, 'home .systemd-user-status.json: residual'],
        'lib/mediaStackWatchdog.php' => [1, 'home .media-stack-status.json: residual'],
        'lib/resources/processor.php' => [1, 'home .resourceData: residual'],
        'lib/traffic/storage.php' => [2, 'home traffic data: permissionsPolicy'],
        'lib/quotaSnapshot.php' => [1, 'home .quota: permissionsPolicy'],
        'lib/user/integerSetting.php' => [2, 'home root-owned integer settings: registry, residual'],
        'lib/update/users/rootStageDelivery.php' => [1, 'over-quota skeleton delivery, handed back by the permission refresh (ADR 0207)'],
        'lib/lighttpd/userFileSerialized.php' => [1, 'helper: callers above'],
        'lib/lighttpd/userFileWrite.php' => [1, 'helper: callers above'],
        'lib/lighttpd/userFileReplace.php' => [2, 'helper: callers above'],
        'lib/lighttpd/userFileMetadata.php' => [1, 'helper: callers above'],
        'lib/user/qbittorrentResume.php' => [1, '/run/pmss/qbittorrent-resume'],
        'lib/systemdControlChannelRecord.php' => [1, 'runtime dir systemd-control-channel-failure.json, not a home'],
        'lib/lighttpd/watchdogCustomConfig.php' => [1, 'lighttpd watchdog runtime state'],
        'lib/lighttpd/watchdogNginxLogReader.php' => [1, 'lighttpd watchdog runtime state'],
        'lib/cgroup/ioCeilingHistory.php' => [2, '/var/run/pmss and /var/lib/pmss'],
        'lib/cgroup/dynamicIopsShadow.php' => [2, '/var/run/pmss and /var/lib/pmss'],
        'lib/cgroup/dynamicIopsContention.php' => [1, '/var/run/pmss'],
        'cron/liveStatsLog.php' => [1, '/var/run/pmss/liveStats'],
        'util/remote/fleetCompare.php' => [1, 'host fleet-compare file, not a home'],
    ];

    private function entry(string $path, int $uid = 0, string $type = 'f', string $kind = 'o'): array
    {
        return ['kind' => $kind, 'uid' => $uid, 'gid' => 1000, 'mode' => '640', 'type' => $type, 'path' => $path];
    }

    public function testAllowlistIsDerivedFromTheRegistriesAndCarriesNoSentinelName(): void
    {
        $allowed = \pmssHomeOwnerScanRootPaths();
        foreach (array_keys(\pmssHomeMarkerRegistry()) as $marker) {
            $this->assertTrue(isset($allowed[$marker]), "marker {$marker} must be allowed");
        }
        [, $owners] = \pmssUserPermissionsPolicy('scanaccount', \pmssTrafficDataPaths('scanaccount', '/home'));
        foreach ($owners as $item) {
            if (strpos((string) $item[1], 'root:') === 0) {
                $this->assertTrue(isset($allowed[substr((string) $item[0], strlen('/home/scanaccount/'))]), "{$item[0]} must be allowed");
            }
        }
        foreach (['.planDisplay', '.quota', '.trafficData', '.rtorrent.rc', '.bashrc', '.lighttpd.conf', 'www/rutorrent/conf/config.php', '.resourceData', '.throttle'] as $name) {
            $this->assertTrue(isset($allowed[$name]), "{$name} must be allowed");
        }
        foreach (array_keys($allowed) as $path) {
            $this->assertFalse(strpos($path, 'scanaccount') !== false, 'no sentinel account name in an allowed path');
            $this->assertTrue($path !== '' && $path[0] !== '/', 'allowed paths are home-relative');
        }
    }

    public function testEveryRootOwnedNameTheOwnerWalkSkipsIsAllowed(): void
    {
        $source = $this->pmssReadRepoFile('scripts/lib/user/permissionsOwnership.php');
        $this->assertMatches('/\$excludes = \[(.*?)\];/s', $source);
        preg_match('/\$excludes = \[(.*?)\];/s', $source, $block);
        preg_match_all('/"\/home\/\{\$thisUser\}\/([^"]+)"/', $block[1], $names);
        preg_match_all('/\$trafficPaths\[\'(\w+)\'\]/', $block[1], $keys);
        $traffic = \pmssTrafficDataPaths('scanaccount', '/home');
        $relative = $names[1];
        foreach ($keys[1] as $key) {
            $relative[] = substr($traffic[$key], strlen('/home/scanaccount/'));
        }
        $this->assertTrue(count($relative) >= 15, 'the exclusion block was parsed');
        $allowed = \pmssHomeOwnerScanRootPaths();
        foreach ($relative as $path) {
            $this->assertTrue(isset($allowed[$path]), "owner-walk exclusion {$path} must be on the scan allowlist");
        }
    }

    public function testNewRootOwnedWriterTripsTheInventoryUntilItIsClassified(): void
    {
        $root = dirname(__DIR__, 3);
        $found = $staged = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $relative = substr((string) $file, strlen($root) + 1);
            if (substr($relative, -4) !== '.php' || strpos($relative, 'lib/tests/') === 0) {
                continue;
            }
            $lines = (array) file((string) $file, FILE_IGNORE_NEW_LINES);
            $count = count(preg_grep('/\b(pmssWriteManagedFile|pmssRootStageFileWrite|pmssAppendUserFile|pmssWriteUserFile)\(.*\'root\'/', $lines));
            if ($count > 0) {
                $found[$relative] = $count;
            }
            $count = count(preg_grep('/(?<!function )\b(pmssRootStageFileWrite|pmssManagedSerializedTargetsWrite|pmssUserConfigJsonWrite|pmssAtomicJsonFileWrite)\(/', $lines));
            if ($count > 0) {
                $staged[$relative] = $count;
            }
        }
        $pinned = array_map(static function (array $row): int { return $row[0]; }, self::ROOT_OWNER_WRITERS);
        ksort($found);
        ksort($pinned);
        $this->assertSame($pinned, $found, 'A root-owned writer appeared or went away. If it writes inside /home/<user>, add its name to '
            .'pmssHomeOwnerScanResidualRootPaths() (or its registry) first; then record it in ROOT_OWNER_WRITERS.');
        $pinned = array_map(static function (array $row): int { return $row[0]; }, self::ROOT_STAGE_WRITERS);
        ksort($staged);
        ksort($pinned);
        $this->assertSame($pinned, $staged, 'A root-stage writer call appeared or went away; classify it as above, then record it in ROOT_STAGE_WRITERS.');
    }

    public function testRootWrittenStatusFilesAreAllowedOnlyAsPlainRootFiles(): void
    {
        $allowed = \pmssHomeOwnerScanRootPaths();
        foreach (['.oomKillStatus', '.readLimit', '.config/pmss-user.json', '.systemd-user-status.json', '.media-stack-status.json'] as $name) {
            $this->assertSame(null, \pmssHomeOwnerScanClassify($this->entry($name), $allowed), $name);
            $this->assertSame('root-owned', \pmssHomeOwnerScanClassify($this->entry($name, 0, 'd'), $allowed)['class'], $name);
            $this->assertSame('root-owned', \pmssHomeOwnerScanClassify($this->entry($name, 0, 'l'), $allowed)['class'], $name);
            $this->assertSame('foreign-owned', \pmssHomeOwnerScanClassify($this->entry($name, 1234), $allowed)['class'], $name);
            foreach (['4755', '2640'] as $mode) {
                $this->assertSame('root-owned', \pmssHomeOwnerScanClassify(['mode' => $mode] + $this->entry($name), $allowed)['class'], $name.' '.$mode);
            }
        }
        foreach (['www/public', 'www/rutorrent/share', '.oomKillStatus.bak', 'x/.readLimit', '.config/pmss-user.json.tmp'] as $name) {
            $this->assertSame('root-owned', \pmssHomeOwnerScanClassify($this->entry($name, 0, 'l'), $allowed)['class'], $name);
            $this->assertSame('root-owned', \pmssHomeOwnerScanClassify($this->entry($name), $allowed)['class'], $name);
        }
    }

    public function testClassifyAllowsOnlyRegularRootFilesOnTheList(): void
    {
        $allowed = \pmssHomeOwnerScanRootPaths();
        $this->assertSame(null, \pmssHomeOwnerScanClassify($this->entry('.quota'), $allowed));
        $this->assertSame(null, \pmssHomeOwnerScanClassify($this->entry('www/rutorrent/conf/config.php'), $allowed));
        $this->assertSame('root-owned', \pmssHomeOwnerScanClassify($this->entry('.quota', 0, 'd'), $allowed)['class']);
        $this->assertSame('root-owned', \pmssHomeOwnerScanClassify($this->entry('data/payload.bin'), $allowed)['class']);
        $this->assertSame('foreign-owned', \pmssHomeOwnerScanClassify($this->entry('.quota', 1234), $allowed)['class']);
        $this->assertSame('foreign-owned', \pmssHomeOwnerScanClassify($this->entry('www/x', 998), $allowed)['class']);
        $this->assertSame('root-owned', \pmssHomeOwnerScanClassify($this->entry('www/rutorrent/conf/access.ini'), $allowed)['class']);
    }

    public function testClassifyNamesHomeSetgidAndCapabilityEntries(): void
    {
        $allowed = \pmssHomeOwnerScanRootPaths();
        $this->assertSame('home-owner', \pmssHomeOwnerScanClassify($this->entry('', 0, 'd'), $allowed)['class']);
        $this->assertSame('setgid', \pmssHomeOwnerScanClassify($this->entry('bin/tool', 1000, 'f', 's'), $allowed)['class']);
        $cap = $this->entry('bin/magic', 1000, 'f', 'c') + ['caps' => 'cap_setuid=ep'];
        $found = \pmssHomeOwnerScanClassify($cap, $allowed);
        $this->assertSame('filecap', $found['class']);
        $this->assertStringContainsString('cap_setuid=ep', $found['fingerprint']);
        $this->assertSame('filecap|bin/magic', \pmssHomeOwnerScanFindingKey($found));
    }

    public function testOwnerChangeOrNewModeChangesTheFingerprint(): void
    {
        $allowed = \pmssHomeOwnerScanRootPaths();
        $first = \pmssHomeOwnerScanClassify($this->entry('x/y'), $allowed);
        $mode = $this->entry('x/y');
        $mode['mode'] = '4755';
        $this->assertTrue($first['fingerprint'] !== \pmssHomeOwnerScanClassify($mode, $allowed)['fingerprint']);
        $this->assertSame(\pmssHomeOwnerScanFindingKey($first), \pmssHomeOwnerScanFindingKey(\pmssHomeOwnerScanClassify($mode, $allowed)));
    }
}
