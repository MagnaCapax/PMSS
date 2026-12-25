<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/user/homeOwnerScanPolicy.php';

/** Allowlist derivation, its drift tripwires and the classification rule; no host path is read or written. */
class HomeOwnerScanPolicyTest extends TestCase
{
    /** Every file with a call that gives a managed file the literal owner root, with what it writes (ADR 0359). */
    private const ROOT_OWNER_WRITERS = [
        'util/writeHomeMarker.php' => 'home markers: homeMarkerRegistry',
        'util/writePlanDisplay.php' => 'resource split display copy: residual',
        'lib/lighttpd/userConfigApply.php' => 'home .lighttpd.conf: permissionsPolicy',
        'lib/lighttpd/userFileSerialized.php' => 'home traffic and resource data: permissionsPolicy, residual',
        'lib/user/integerSetting.php' => 'home root-owned integer settings: registry, residual',
        'lib/welcomeMessage.php' => 'home .config/welcome-message.html: residual',
        'lib/lighttpd/userFileWrite.php' => 'default for a managed account path: callers above',
        'lib/lighttpd/userFileReplace.php' => 'helper: callers above',
        'lib/lighttpd/userFileMetadata.php' => 'helper: callers above',
        'lib/resources/log.php' => 'root log appender: /var/log/pmss, not a home',
        'lib/quotaSnapshot.php' => 'refresh stamp kept off /home',
        'cron/liveStatsLog.php' => '/var/lib/pmss/live',
        'lib/motd/Generator.php' => '/etc and /run',
        'lib/nginxConfig/userConfigsGenerate.php' => '/etc/nginx/users',
        'lib/user/usageAlerts.php' => '/var/lib/pmss/usageAlerts',
        'lib/update/apps/pikkumiesAgentboard.php' => '/etc/seedbox/config',
        'lib/user/homeOwnerScanStateWrite.php' => '/var/lib/pmss/ownership-scan',
    ];

    /** Writer calls that reach a root owner with no literal 'root' on the line; in a home they publish through the root stage (#1362). */
    private const ROOT_STAGE_WRITERS = [
        'lib/resources/oomStatus.php' => 'home .oomKillStatus: residual',
        'lib/cgroup/readLimitStatus.php' => 'home .readLimit: residual',
        'lib/user/userConfigStore.php' => 'home .config/pmss-user.json: residual; /etc/seedbox/config/users',
        'lib/userSystemdWatchdog.php' => 'home .systemd-user-status.json: residual',
        'lib/mediaStackWatchdog.php' => 'home .media-stack-status.json: residual',
        'lib/resources/processor.php' => 'home .resourceData: residual',
        'lib/traffic/storage.php' => 'home traffic data: permissionsPolicy',
        'lib/quotaSnapshot.php' => 'home .quota: permissionsPolicy',
        'lib/user/integerSetting.php' => 'home root-owned integer settings: registry, residual',
        'lib/update/users/rootStageDelivery.php' => 'over-quota skeleton delivery, handed back by the permission refresh (ADR 0207)',
        'lib/lighttpd/userFileSerialized.php' => 'helper: callers above',
        'lib/lighttpd/userFileWrite.php' => 'helper: callers above',
        'lib/lighttpd/userFileReplace.php' => 'helper: callers above',
        'lib/lighttpd/userFileMetadata.php' => 'helper: callers above',
        'lib/user/qbittorrentResume.php' => '/run/pmss/qbittorrent-resume',
        'lib/systemdControlChannelRecord.php' => 'runtime dir systemd-control-channel-failure.json, not a home',
        'lib/lighttpd/watchdogCustomConfig.php' => 'lighttpd watchdog runtime state',
        'lib/lighttpd/watchdogNginxLogReader.php' => 'lighttpd watchdog runtime state',
        'lib/cgroup/ioCeilingHistory.php' => '/var/run/pmss and /var/lib/pmss',
        'lib/cgroup/dynamicIopsShadow.php' => '/var/run/pmss and /var/lib/pmss',
        'lib/cgroup/dynamicIopsContention.php' => '/var/run/pmss',
        'cron/liveStatsLog.php' => '/var/run/pmss/liveStats',
        'util/remote/fleetCompare.php' => 'host fleet-compare file, not a home',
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
        $this->assertTrue($relative !== [], 'the exclusion block was parsed');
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
        // Only a writer in a file nobody classified trips this: the classification above is the review.
        $this->assertSame([], array_values(array_diff(array_keys($found), array_keys(self::ROOT_OWNER_WRITERS))),
            'A root-owned writer appeared. If it writes inside /home/<user>, add its name to '
            .'pmssHomeOwnerScanResidualRootPaths() (or its registry) first; then record its file in ROOT_OWNER_WRITERS.');
        $this->assertSame([], array_values(array_diff(array_keys($staged), array_keys(self::ROOT_STAGE_WRITERS))),
            'A root-stage writer call appeared; classify it as above, then record its file in ROOT_STAGE_WRITERS.');
    }
    public function testRootWrittenStatusFilesAreAllowedOnlyAsPlainRootFiles(): void
    {
        $allowed = \pmssHomeOwnerScanRootPaths();
        foreach (['.oomKillStatus', '.readLimit', '.config/pmss-user.json', '.systemd-user-status.json', '.media-stack-status.json'] as $name) {
            $this->assertSame(null, \pmssHomeOwnerScanClassify($this->entry($name), $allowed), $name);
            $this->assertSame('root-owned', \pmssHomeOwnerScanClassify($this->entry($name, 0, 'd'), $allowed)['class'], $name);
            $this->assertSame('root-owned', \pmssHomeOwnerScanClassify($this->entry($name, 0, 'l'), $allowed)['class'], $name);
            $this->assertSame('foreign-owned', \pmssHomeOwnerScanClassify($this->entry($name, 1234), $allowed)['class'], $name);
            $this->assertSame('setuid', \pmssHomeOwnerScanClassify(['mode' => '4755'] + $this->entry($name), $allowed)['class'], $name.' 4755');
            $this->assertSame('root-owned', \pmssHomeOwnerScanClassify(['mode' => '2640'] + $this->entry($name), $allowed)['class'], $name.' 2640');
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
        $mode['mode'] = '600';
        $this->assertTrue($first['fingerprint'] !== \pmssHomeOwnerScanClassify($mode, $allowed)['fingerprint']);
        $this->assertSame(\pmssHomeOwnerScanFindingKey($first), \pmssHomeOwnerScanFindingKey(\pmssHomeOwnerScanClassify($mode, $allowed)));
        $owner = \pmssHomeOwnerScanClassify($this->entry('x/y', 1234), $allowed);
        $this->assertTrue($first['fingerprint'] !== $owner['fingerprint'] && \pmssHomeOwnerScanFindingKey($first) !== \pmssHomeOwnerScanFindingKey($owner));
        // The setuid bit is a class of its own, so a file that gains it is one new setuid finding while its root-owned row resolves.
        $mode['mode'] = '4755';
        $setuid = \pmssHomeOwnerScanClassify($mode, $allowed);
        $this->assertSame(['setuid|x/y', 'root-owned|x/y'], [\pmssHomeOwnerScanFindingKey($setuid), \pmssHomeOwnerScanFindingKey($first)]);
        $this->assertTrue($first['fingerprint'] !== $setuid['fingerprint']);
    }

    public function testSetuidFileOwnedByRootOrAnotherAccountIsItsOwnClassWhateverTheName(): void
    {
        $allowed = \pmssHomeOwnerScanRootPaths();
        // path, uid, mode text as find prints it, type, expected class (null: expected, no finding)
        $cases = [
            ['bin/helper', 0, '4755', 'f', 'setuid'],
            ['bin/helper', 0, '4000', 'f', 'setuid'],
            ['bin/helper', 0, '6755', 'f', 'setuid'],
            ['bin/helper', 1234, '4755', 'f', 'setuid'],
            ['.quota', 0, '4755', 'f', 'setuid'],
            ['.oomKillStatus', 0, '6750', 'f', 'setuid'],
            ['.quota', 0, '640', 'f', null],
            ['bin/helper', 0, '644', 'f', 'root-owned'],
            ['bin/helper', 0, '2755', 'f', 'root-owned'],
            ['bin/helper', 0, '1777', 'f', 'root-owned'],
            ['bin/helper', 1234, '2755', 'f', 'foreign-owned'],
            ['bin/helper', 0, '4755', 'd', 'root-owned'],
            ['bin/helper', 0, '4755', 'l', 'root-owned'],
            ['bin/helper', 0, '', 'f', 'root-owned'],
            ['bin/helper', 0, 'abc', 'f', 'root-owned'],
            ['bin/helper', 0, '4985', 'f', 'root-owned'],
            ['bin/helper', 0, '47550000', 'f', 'root-owned'],
            ['bin/helper', 0, "4755\n", 'f', 'root-owned'],
        ];
        foreach ($cases as [$path, $uid, $mode, $type, $expected]) {
            $found = \pmssHomeOwnerScanClassify(['mode' => $mode] + $this->entry($path, $uid, $type), $allowed);
            $this->assertSame($expected, $found === null ? null : $found['class'], "{$path} uid {$uid} mode '{$mode}' type {$type}");
        }
        $found = \pmssHomeOwnerScanClassify(['mode' => '4755'] + $this->entry('bin/helper', 1234), $allowed);
        $this->assertSame(['setuid|bin/helper', 1234, '1234:1000:4755:f'], [\pmssHomeOwnerScanFindingKey($found), $found['uid'], $found['fingerprint']]);
        // Below data/ the name is the customer's own, so the finding carries the stable hash and never the name.
        $below = \pmssHomeOwnerScanClassify(['mode' => '4755'] + $this->entry('data/private name.bin'), $allowed);
        $this->assertSame('setuid', $below['class']);
        $this->assertTrue(strpos($below['path'], 'data/~') === 0 && strpos($below['path'], 'private') === false);
    }

    public function testSetgidAndCapabilityRecordsKeepTheirOwnClassEvenWithASetuidMode(): void
    {
        $allowed = \pmssHomeOwnerScanRootPaths();
        $this->assertSame('setgid', \pmssHomeOwnerScanClassify(['mode' => '6755'] + $this->entry('bin/tool', 1000, 'f', 's'), $allowed)['class']);
        $this->assertSame('filecap', \pmssHomeOwnerScanClassify(['mode' => '4755'] + $this->entry('bin/magic', 1000, 'f', 'c'), $allowed)['class']);
        $this->assertSame('home-owner', \pmssHomeOwnerScanClassify(['mode' => '4755'] + $this->entry('', 0, 'd'), $allowed)['class']);
    }
}
