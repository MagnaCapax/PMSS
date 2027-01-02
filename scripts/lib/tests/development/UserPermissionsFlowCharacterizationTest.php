<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../lighttpd/rcloneSocket.php';

/** Permission convergence traces use synthetic observations and never run a repair command. */
class UserPermissionsFlowCharacterizationTest extends InputObservationTestCase
{
    /** Freeze phase order, independent owner/mode guards and ordinary failed repair results. */
    public function testRepairTraceAndEveryThrowableBoundary(): void
    {
        $script = $this->pmssObservationLibraryFixture('PermissionFlowFixture', 'scripts/lib/user/permissions.php', <<<'PHP'
function pmssUserPermissionsHomePrepare($user, $home, $ids) { observeNumbered(['prepare', $user, $home, $ids]); }
function pmssTrafficDataPaths($user) { return ['normal' => '/fixture/normal', 'local' => '/fixture/missing']; }
function pmssUserPermissionsPolicy($user, $paths) {
    return [
        [['/fixture/trusted', 0640], ['/fixture/untrusted', 0600], ['/fixture/config', 0770, true, true]],
        [['/fixture/trusted', 'root:fixtur01'], ['/fixture/untrusted', 'root:fixtur01'],
            ['/fixture/plain', 'root:root'], ['/fixture/lighttpd', 'fixtur01:fixtur01', true]],
    ];
}
function pmssUserRootArtifactWriters($user, $paths) {
    return ['/fixture/trusted' => 'writer-one', '/fixture/untrusted' => 'writer-two', '/fixture/normal' => 'traffic'];
}
function clearstatcache($real, $path) {}
function lstat($path) { return $path === '/fixture/missing' ? false : ['uid' => $path === '/fixture/untrusted' ? 1001 : 0]; }
function pmssUserRootArtifactRepairable($user, $path, $stat, $writer) {
    observeNumbered(['gate', $path, $stat, $writer]); return $stat['uid'] === 0;
}
function pmssTrafficSetImmutable($path, $flag) { observeNumbered(['immutable', $path, $flag]); return false; }
function pmssUserPermissionsOwnerWalk($user, $ids, $paths) { observeNumbered(['walk', $user, $ids, $paths]); }
function pmssUserPermissionsOpenedGroupSet($user, $home, $path, $group, $uid) {
    observeNumbered(['group', $path, $group, $uid]); return false;
}
function pmssUserPermissionsOwnerApply($home, $path, $owner, $predicate = '', $recursive = false) {
    observeNumbered(['owner', $path, $owner, $predicate, $recursive]);
}
function pmssUserPermissionsAccountRun($user, $home, $paths, $command) { observeNumbered(['account', $paths, $command]); }
function pmssUserPermissionsModeApply($user, $home, $uid, $path, $mode, $recursive = false, $strip = false) {
    observeNumbered(['mode', $path, $mode, $recursive, $strip]);
}
function file_exists($path) { observeNumbered(['exists', $path]); return $GLOBALS['ssh']; }
PHP
        , ['observeNumbered']);
        $script .= FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([false, true] as $ssh) {
    $GLOBALS['events'] = $GLOBALS['faults'] = [];
    pmssUserPermissionsConverge('fixtur01', '/home/fixtur01', ['uid' => 1001, 'gid' => 1002]);
    $trace = $GLOBALS['events']; $observations = [];
    for ($position = 1; $position <= count($trace); $position++) {
        foreach ([new \RuntimeException('fixture fault'), new \Error('fixture fault')] as $failure) {
            $GLOBALS['events'] = []; $GLOBALS['faults'] = [$position => $failure];
            [, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\pmssUserPermissionsConverge',
                ['fixtur01', '/home/fixtur01', ['uid' => 1001, 'gid' => 1002]]);
            $observations[] = [$position, $caught === $failure, $GLOBALS['events']];
        }
    }
    $rows[] = [$trace, $observations];
}
PHP);
        $ids = ['uid' => 1001, 'gid' => 1002];
        $expected = [
            ['prepare', 'fixtur01', '/home/fixtur01', $ids],
            ['gate', '/fixture/trusted', ['uid' => 0], 'writer-one'],
            ['gate', '/fixture/untrusted', ['uid' => 1001], 'writer-two'],
            ['gate', '/fixture/normal', ['uid' => 0], 'traffic'],
            ['immutable', '/fixture/normal', false],
            ['walk', 'fixtur01', $ids, ['normal' => '/fixture/normal', 'local' => '/fixture/missing']],
            ['group', '/fixture/trusted', 'fixtur01', 0],
            ['owner', '/fixture/plain', 'root:root', '', false],
            ['owner', '/fixture/lighttpd', 'fixtur01:fixtur01', "\( -not -user 'fixtur01' -o -not -group 'fixtur01' \)", true],
            ['account', ['/home/fixtur01'],
                "find '/home/fixtur01' -xdev -ignore_readdir_race \( -path '/home/fixtur01/.local' -o -path '/home/fixtur01/.config' -o -path '/home/fixtur01/.cache/openclaw' -o -path '/home/fixtur01/.openclaw/client' -o -path '/home/fixtur01/.lighttpd/rclone' -o -type d -not -uid 1001 \) -prune -o -type d -not -perm 0750 -exec chmod 0750 {} +"],
            ['account', ['/home/fixtur01'],
                "test ! -d '/home/fixtur01/.cache/openclaw' || find '/home/fixtur01/.cache/openclaw' -xdev -ignore_readdir_race -type d -not -uid 1001 -prune -o -type d -name 'sqlite-*' -not -perm 0700 -exec chmod 0700 {} +"],
            ['account', ['/home/fixtur01/www'],
                "find '/home/fixtur01/www' -xdev -ignore_readdir_race -type d -not -uid 1001 -prune -o -type f -links 1 -uid 1001 -perm /0111 -exec chmod a-x {} +"],
            ['mode', '/fixture/trusted', 0640, false, false],
            ['mode', '/fixture/config', 0770, true, true],
            ['exists', '/home/fixtur01/.ssh'],
        ];
        foreach ($this->pmssRunInlinePhpJson($script) as $ssh => [$trace, $faults]) {
            $complete = $expected;
            if ($ssh) $complete[] = ['mode', '/home/fixtur01/.ssh', 0750, false, false];
            $complete[] = ['immutable', '/fixture/normal', true];
            $this->assertSame($complete, $trace);
            foreach ($faults as [$position, $identity, $calls]) {
                $this->assertTrue($identity);
                $this->assertSame(array_slice($complete, 0, $position), $calls);
            }
            $this->assertSame(count($complete) * 2, count($faults));
            if (!$ssh) {
                // Run the actual rendered directory walk only in a disposable home.
                $home = $this->pmssMakeTempDir('pmss-permission-data-');
                preg_match_all("/-path '([^']+)'/", $trace[9][2], $pruned);
                $this->assertSame(dirname(\pmssLighttpdRcloneSocketPath('/home/fixtur01')), end($pruned[1]));
                foreach (['data/nested/child', '.local/nested', '.config/nested', '.lighttpd/rclone', '.lighttpd/sibling', '.openclaw/client', '.openclaw/logs'] as $relative) {
                    $this->pmssEnsureDir($home.'/'.$relative);
                }
                $this->pmssWriteFile($home.'/data/nested/file', 'payload');
                foreach (['data', 'data/nested', 'data/nested/child', '.local/nested', '.config/nested',
                    '.lighttpd/rclone', '.lighttpd/sibling', '.openclaw/client', '.openclaw/logs', 'data/nested/file'] as $relative) {
                    $this->assertTrue(chmod($home.'/'.$relative, 0777));
                }
                $command = str_replace(['/home/fixtur01', '-uid 1001'], [$home, '-uid '.posix_geteuid()], $trace[9][2]);
                $result = $this->pmssExecShellCommand($command);
                $this->assertSame(0, $result['rc'], $result['output']);
                foreach (['data' => 0750, 'data/nested' => 0750, 'data/nested/child' => 0750,
                    '.local/nested' => 0777, '.config/nested' => 0777, '.lighttpd/rclone' => 0777,
                    '.lighttpd/sibling' => 0750, '.openclaw/client' => 0777, '.openclaw/logs' => 0750, 'data/nested/file' => 0777] as $relative => $mode) {
                    clearstatcache(true, $home.'/'.$relative);
                    $this->assertSame($mode, fileperms($home.'/'.$relative) & 07777, $relative);
                }
                $this->assertOpenClawStagingModes($trace[9][2], $trace[10][2]);
            }
        }
    }

    /**
     * Run the rendered home walk and the staging repair, in that order, in disposable homes only:
     * OpenClaw's private SQLite directories end at 0700 (#1473), nothing else under its cache is
     * touched, every other folder still ends at 0750, and a home without OpenClaw is unchanged.
     */
    private function assertOpenClawStagingModes(string $walk, string $repair): void
    {
        $run = function (string $home) use ($walk, $repair): void {
            foreach ([$walk, $repair] as $command) {
                $result = $this->pmssExecShellCommand(str_replace(['/home/fixtur01', '-uid 1001'], [$home, '-uid '.posix_geteuid()], $command));
                $this->assertSame([0, ''], [$result['rc'], $result['output']]);
            }
        };
        $make = function (string $home, array $starts): void {
            foreach ($starts as $relative => $mode) {
                $this->pmssEnsureDir($home.'/'.$relative, 0700);
            }
            foreach ($starts as $relative => $mode) {
                $this->assertTrue(chmod($home.'/'.$relative, $mode));
            }
        };
        $read = function (string $home, array $starts): array {
            clearstatcache();
            $seen = [];
            foreach ($starts as $relative => $mode) {
                $seen[$relative] = fileperms($home.'/'.$relative) & 07777;
            }
            return $seen;
        };

        // An account with OpenClaw: the staging directories come back to 0700 whatever they were,
        // the cache's own folders are left as OpenClaw made them, ordinary folders get 0750.
        $base = $this->pmssMakeTempDir('pmss-openclaw-staging-');
        $home = $base.'/home';
        $starts = ['.cache' => 0777, '.cache/other' => 0777, '.cache/openclaw' => 0755,
            '.cache/openclaw/sqlite-private' => 0700, '.cache/openclaw/sqlite-group' => 0750,
            '.cache/openclaw/sqlite-open' => 0777, '.cache/openclaw/profile' => 0755,
            '.cache/openclaw/profile/sqlite-deep' => 0750, '.cache/openclaw/logs' => 0777, 'data/nested' => 0777];
        $make($home, $starts);
        $this->pmssWriteFile($home.'/.cache/openclaw/sqlite-file', 'not a folder');
        $this->assertTrue(chmod($home.'/.cache/openclaw/sqlite-file', 0644));
        $run($home);
        $this->assertSame(['.cache' => 0750, '.cache/other' => 0750, '.cache/openclaw' => 0755,
            '.cache/openclaw/sqlite-private' => 0700, '.cache/openclaw/sqlite-group' => 0700,
            '.cache/openclaw/sqlite-open' => 0700, '.cache/openclaw/profile' => 0755,
            '.cache/openclaw/profile/sqlite-deep' => 0700, '.cache/openclaw/logs' => 0777, 'data/nested' => 0750],
            $read($home, $starts));
        $this->assertSame(0644, fileperms($home.'/.cache/openclaw/sqlite-file') & 07777, 'a file named like a staging folder is left alone');
        $run($home);
        $this->assertSame(['.cache/openclaw/sqlite-group' => 0700], $read($home, ['.cache/openclaw/sqlite-group' => 0]), 'a second pass keeps 0700');

        // No OpenClaw (with and without ~/.cache): the repair ends quietly, creates nothing, other folders get 0750.
        $plain = $base.'/plain';
        $make($plain, ['.cache/other' => 0777, 'data' => 0777]);
        $run($plain);
        $this->assertSame(['.cache/other' => 0750, 'data' => 0750], $read($plain, ['.cache/other' => 0, 'data' => 0]));
        $this->assertFalse(file_exists($plain.'/.cache/openclaw'));
        $bare = $base.'/bare';
        $make($bare, ['data' => 0777]);
        $run($bare);
        $this->assertFalse(file_exists($bare.'/.cache'));

        // Links are never followed: a link at the cache folder or at a staging name leaves its target as it was.
        $linked = $base.'/linked';
        $outside = $base.'/outside';
        $make($linked, ['.cache/openclaw' => 0700, 'data/victim' => 0750]);
        $make($outside, ['sqlite-elsewhere' => 0750]);
        $this->assertTrue(symlink($linked.'/data/victim', $linked.'/.cache/openclaw/sqlite-link'));
        $run($linked);
        $this->assertSame(['data/victim' => 0750], $read($linked, ['data/victim' => 0]), 'a link named like a staging folder is not followed');
        $swapped = $base.'/swapped';
        $make($swapped, ['.cache' => 0750]);
        $this->assertTrue(symlink($outside, $swapped.'/.cache/openclaw'));
        $run($swapped);
        $this->assertSame(['sqlite-elsewhere' => 0750], $read($outside, ['sqlite-elsewhere' => 0]), 'a link at the cache folder is not followed');
    }

    /** Lock complete owner-walk command bytes, pruning order and subordinate-ID reporting. */
    public function testOwnershipWalkCommandAndSubordinateRanges(): void
    {
        $script = <<<'PHP'
namespace PermissionWalkFixture;
function pmssSubordinateIdRanges($user, $id, $kind) {
    $GLOBALS['calls'][] = ['ranges', $user, $id, $kind]; return $GLOBALS['ranges'][$kind];
}
function pmssUserLog($user, $message) { $GLOBALS['calls'][] = ['log', $user, $message]; }
function pmssUserPermissionsRun($command) { $GLOBALS['calls'][] = ['command', $command]; }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/permissionsOwnership.php', 'PermissionWalkFixture');
        $script .= FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([['uid' => [], 'gid' => []], ['uid' => [[100000, 65536]], 'gid' => [[200000, 10]]]] as $ranges) {
    $GLOBALS['calls'] = [];
    pmssUserPermissionsOwnerWalk('fixtur01', ['uid' => 1001, 'gid' => 1002],
        ['normal' => '/fixture/normal', 'local' => '/fixture/local',
            'ingress' => '/fixture/ingress', 'ingressLocal' => '/fixture/ingress-local']);
    $rows[] = $GLOBALS['calls'];
}
PHP);
        $command = "find '/home/fixtur01' -xdev -ignore_readdir_race -mindepth 1 -path '/home/fixtur01/.local' -prune -o"
            ." -path '/home/fixtur01/data' -prune -o";
        foreach (['/home/fixtur01/.quota', '/home/fixtur01/.planDisplay', '/home/fixtur01/.resourceData', '/home/fixtur01/.throttle',
            '/home/fixtur01/.billingServiceId', '/home/fixtur01/.billingId', '/home/fixtur01/.billingClientId',
            '/home/fixtur01/.notifyEmail', '/fixture/normal', '/fixture/local', '/fixture/ingress', '/fixture/ingress-local',
            '/home/fixtur01/.rtorrent.rc', '/home/fixtur01/www/rutorrent/conf/config.php',
            '/home/fixtur01/.bashrc', '/home/fixtur01/.profile', '/home/fixtur01/.lighttpd.conf'] as $path) {
            $command .= " -not -path '".$path."'";
        }
        $command .= ' -not -type l \( ! -type f -o -links 1 \)';
        foreach ($this->pmssRunInlinePhpJson($script) as $withRanges => $trace) {
            $expected = [['ranges', 'fixtur01', 1001, 'uid'], ['ranges', 'fixtur01', 1002, 'gid']];
            if ($withRanges) $expected[] = ['log', 'fixtur01',
                'userPermissions: honoured 1 subordinate uid ranges and 1 subordinate gid ranges'];
            $suffix = $withRanges
                ? " \( -not \( -uid 1001 -o \( -uid +99999 -uid -165536 \) \) -o -not \( -gid 1002 -o \( -gid +199999 -gid -200010 \) \) \)"
                : ' \( -not -uid 1001 -o -not -gid 1002 \)';
            $expected[] = ['command', $command.$suffix." -execdir chown -h '1001:1002' {} +"];
            $this->assertSame($expected, $trace);
        }
    }

    /** Home ownership checks and bin fallbacks retain their short circuits and diagnostics. */
    public function testHomePreparationTrace(): void
    {
        $script = <<<'PHP'
namespace PermissionHomeFixture;
function fileowner($path) { return $GLOBALS['owner']; }
function filegroup($path) { return $GLOBALS['group']; }
function fwrite($stream, $message) { $GLOBALS['calls'][] = ['stderr', $message]; return strlen($message); }
function pmssUserPermissionsOwnerApply($home, $path, $owner) { $GLOBALS['calls'][] = ['owner', $path, $owner]; }
function pmssUserLog($user, $message) { $GLOBALS['calls'][] = ['log', $message]; }
function is_dir($path) { return $GLOBALS['directories']; }
function pmssAccountPathRun($user, $home, $paths, $command) {
    $GLOBALS['calls'][] = ['mkdir', $paths, $command]; return $GLOBALS['created'];
}
function pmssEnsureUserHomeDir($user, $home, $relative, $mode) {
    $GLOBALS['calls'][] = ['fallback', $relative, $mode]; return $GLOBALS['fallback'];
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/permissionsHome.php', 'PermissionHomeFixture');
        $script .= FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([[1001, 1002, true, false, false], [false, 0, true, false, false],
    [0, false, true, false, false], [0, 0, false, true, false],
    [1001, 1002, false, false, true], [1001, 1002, false, false, false]] as $case) {
    [$owner, $group, $directories, $created, $fallback] = $case;
    $GLOBALS['calls'] = [];
    pmssUserPermissionsHomePrepare('fixtur01', '/home/fixtur01', ['uid' => 1001, 'gid' => 1002]);
    $rows[] = $GLOBALS['calls'];
}
PHP);
        $created = $fallback = $failed = [];
        foreach (['.bin', 'bin'] as $name) {
            $mkdir = ['mkdir', ['/home/fixtur01/'.$name], "mkdir -m 750 -- '/home/fixtur01/".$name."'"];
            $log = ['log', 'userPermissions: created ~/'.$name.' with safe ownership'];
            $created[] = $mkdir; $created[] = $log;
            $fallback[] = $mkdir; $fallback[] = ['fallback', $name, 0750]; $fallback[] = $log;
            $failed[] = $mkdir; $failed[] = ['fallback', $name, 0750];
        }
        $this->assertSame([[], [], [], array_merge([
            ['stderr', "[WARN] Fixing home directory ownership for /home/fixtur01 (uid=0 gid=0 expected uid=1001 gid=1002)\n"],
            ['owner', '/home/fixtur01', '1001:1002'],
            ['log', 'userPermissions: fixed home ownership (uid=1001 gid=1002, was uid=0 gid=0)'],
        ], $created), $fallback, $failed], $this->pmssRunInlinePhpJson($script));
    }

    /** Keep the complete declarative policy order and the only recursive owner contract. */
    public function testModeAndOwnerPolicySnapshot(): void
    {
        require_once $this->pmssRepoPath('scripts/lib/user/permissionsPolicy.php');
        $home = '/home/fixtur01';
        $traffic = ['normal' => '/fixture/normal', 'local' => '/fixture/local',
            'ingress' => '/fixture/ingress', 'ingressLocal' => '/fixture/ingress-local'];
        [$modes, $owners] = \pmssUserPermissionsPolicy('fixtur01', $traffic);
        $expectedModes = [
            ['', 01770], ['/.bin', 0750, true], ['/bin', 0750, true], ['/.viminfo', 0640], ['/.quota', 0640],
            ['/.billingServiceId', 0640], ['/.billingId', 0640], ['/.billingClientId', 0640], ['/.notifyEmail', 0640],
            ['/.profile', 0644], ['/.bash_history', 0640], ['/.bashrc', 0644], ['/.bashrc.user', 0640],
            ['/radarr-sonarr.txt', 0644], ['/.tmp', 0770], ['/.config', 0770, true, true],
            ['/.trafficData', 0640], ['/.trafficDataIngress', 0640], ['/.rtorrent.rc', 0644],
            ['/watch', 0750, true], ['/session', 0750, true], ['/data', 0750], ['/.*.php', 0750],
            ['/.scriptsInc.php', 0640], ['/.lighttpd.conf', 0644], ['/.lighttpd', 0775],
            ['/.lighttpd/php.ini', 0640], ['/.lighttpd/.htpasswd', 0640], ['/.lighttpd/compress', 0770],
            ['/.lighttpd/upload', 0770], ['/.lighttpd/rclone', 0700], ['/.openclaw/client', 0700], ['/www/rutorrent/conf/config.php', 0754],
            ['/www/rutorrent/plugins/create/inner.sh', 0750], ['/www/rutorrent/plugins/create/buildtorrent.sh', 0750],
            ['/www/rutorrent/plugins/create/createtorrent.sh', 0750], ['/www/rutorrent/plugins/create/mktorrent.sh', 0750],
            ['/www/rutorrent/plugins/create/transmissioncli.sh', 0750], ['/www/rutorrent/plugins/create/transmissioncreate.sh', 0750],
            ['/www/rutorrent/plugins/erasedata/fin.sh', 0750], ['/www/rutorrent/plugins/unpack/unall_dir.sh', 0750],
            ['/www/rutorrent/plugins/unpack/unrar_dir.sh', 0750], ['/www/rutorrent/plugins/unpack/unrar_file.sh', 0750],
            ['/www/rutorrent/plugins/unpack/unzip_dir.sh', 0750], ['/www/rutorrent/plugins/unpack/unzip_file.sh', 0750],
            ['/.irssi', 0750], ['/.sync', 0750],
        ];
        foreach ($expectedModes as &$row) $row[0] = $home.$row[0];
        unset($row);
        $this->assertSame($expectedModes, $modes);
        $this->assertSame([
            [$home.'/.lighttpd/.htpasswd', 'fixtur01:fixtur01'], [$home.'/.lighttpd', 'fixtur01:fixtur01', true],
            [$home.'/.quota', 'root:fixtur01'], [$home.'/.billingServiceId', 'root:fixtur01'],
            [$home.'/.billingId', 'root:fixtur01'], [$home.'/.billingClientId', 'root:fixtur01'],
            [$home.'/.notifyEmail', 'root:fixtur01'], ['/fixture/normal', 'root:fixtur01'],
            ['/fixture/local', 'root:fixtur01'], ['/fixture/ingress', 'root:fixtur01'], ['/fixture/ingress-local', 'root:fixtur01'],
            [$home.'/data', 'fixtur01:fixtur01'], [$home.'/www/rutorrent/share/users/fixtur01/settings', 'fixtur01:fixtur01'],
            [$home.'/www/rutorrent/share/users/fixtur01/settings/retrackers.dat', 'fixtur01:fixtur01'],
            [$home.'/www/rutorrent/share/users/fixtur01', 'fixtur01:fixtur01'],
            [$home.'/www/rutorrent/share/users/fixtur01/torrents', 'fixtur01:fixtur01'], [$home.'/.rtorrent.rc', 'root:root'],
            [$home.'/www/rutorrent/conf/config.php', 'root:root'], [$home.'/.bashrc', 'root:root'],
            [$home.'/.profile', 'root:root'], [$home.'/.lighttpd.conf', 'root:root'],
        ], $owners);
    }
}
