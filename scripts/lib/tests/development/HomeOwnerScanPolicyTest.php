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
        $found = [];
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
        }
        $pinned = array_map(static function (array $row): int { return $row[0]; }, self::ROOT_OWNER_WRITERS);
        ksort($found);
        ksort($pinned);
        $this->assertSame($pinned, $found, 'A root-owned writer appeared or went away. If it writes inside /home/<user>, add its name to '
            .'pmssHomeOwnerScanResidualRootPaths() (or its registry) first; then record it in ROOT_OWNER_WRITERS.');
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
