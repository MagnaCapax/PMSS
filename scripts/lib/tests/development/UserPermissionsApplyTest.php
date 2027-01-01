<?php
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/user/permissionsApply.php';
require_once dirname(__DIR__, 2).'/shell.php';
require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';

/** userPermissions repairs act on the entry they checked, never on a renamed or linked replacement. */
class UserPermissionsApplyTest extends LibraryFixtureTestCase
{
    protected function pmssTempDirFixtureArguments(): array { return ['tempDir', 'pmss-user-permissions-apply-']; }

    protected function setUp(): void
    {
        parent::setUp();
        unset($GLOBALS['PMSS_USER_PERMISSIONS_FAILED_COUNT'], $GLOBALS['PMSS_USER_PERMISSIONS_FIRST_FAILED_COMMAND']);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['PMSS_USER_PERMISSIONS_FAILED_COUNT'], $GLOBALS['PMSS_USER_PERMISSIONS_FIRST_FAILED_COMMAND']);
        parent::tearDown();
    }

    private function file(string $path, int $mode, string $content = 'kept'): string
    {
        $this->pmssWriteFile($path, $content);
        $this->assertTrue(chmod($path, $mode));
        return $path;
    }

    private function mode(string $path): int
    {
        clearstatcache(true, $path);
        return fileperms($path) & 07777;
    }

    private function mtime(string $path): int
    {
        clearstatcache(true, $path);
        return lstat($path)['mtime'];
    }

    /** The literal socket-folder policy repairs old modes without creating paths or following links. */
    public function testRcloneSocketDirectoryPolicyRestoresOnlyTheExistingDirectory(): void
    {
        require_once $this->pmssRepoPath('scripts/lib/user/permissionsPolicy.php');
        $prefix = '/home/fixtur01';
        [$items] = \pmssUserPermissionsPolicy('fixtur01',
            array_fill_keys(['normal', 'local', 'ingress', 'ingressLocal'], '/fixture/unused'));
        $rows = array_values(array_filter($items, static function (array $row) use ($prefix): bool {
            return $row[0] === $prefix.'/.lighttpd/rclone';
        }));
        $this->assertSame([[$prefix.'/.lighttpd/rclone', 0700]], $rows);
        $row = $rows[0];
        $home = $this->pmssEnsureDir($this->tempDir.'/home');
        $directory = $home.substr($row[0], strlen($prefix));
        $apply = function () use ($home, $directory, $row): void {
            \pmssUserPermissionsModeApply($this->pmssCurrentOwner(), $home, posix_geteuid(),
                $directory, $row[1], $row[2] ?? false, $row[3] ?? false);
        };
        $apply();
        $this->assertFalse(file_exists($home.'/.lighttpd'), 'an absent socket folder creates nothing');
        $child = $this->pmssEnsureDir($directory.'/child');
        $this->assertTrue(chmod($child, 0777));
        foreach ([0750, 0700, 0777] as $mode) {
            $this->assertTrue(chmod($directory, $mode));
            $apply();
            $this->assertSame(0700, $this->mode($directory));
            $this->assertSame(0777, $this->mode($child), 'the row is not recursive');
        }
        // A link in place of the folder keeps its target's mode, even within the same home.
        $this->assertTrue(rename($directory, $home.'/target'));
        $this->assertTrue(chmod($home.'/target', 0750));
        $this->pmssCreateSymlinkOrSkip($home.'/target', $directory);
        $apply();
        $this->assertTrue(is_link($directory));
        $this->assertSame(0750, $this->mode($home.'/target'));
        $this->assertSame(0, $GLOBALS['PMSS_USER_PERMISSIONS_FAILED_COUNT'] ?? 0);
    }

    public function testStripOnlyKeepsStricterModesAndClearsOtherBits(): void
    {
        $home = $this->pmssEnsureDir($this->tempDir.'/home');
        $config = $this->pmssEnsureDir($home.'/.config');
        $this->assertTrue(chmod($config, 0755));
        $private = $this->pmssEnsureDir($config.'/private');
        $this->assertTrue(chmod($private, 0700));
        $secret = $this->file($private.'/secret', 0600);
        $readable = $this->file($config.'/readable', 0644);
        $open = $this->file($config.'/open', 0777);
        $setuid = $this->file($config.'/setuid', 04755);
        $hard = $this->file($config.'/hard', 0644);
        $this->assertTrue(link($hard, $config.'/hard2'));

        \pmssUserPermissionsModeApply($this->pmssCurrentOwner(), $home, posix_geteuid(), $config, 0770, true, true);

        $this->assertSame(0750, $this->mode($config));
        $this->assertSame(0700, $this->mode($private));
        $this->assertSame(0600, $this->mode($secret));
        $this->assertSame(0640, $this->mode($readable));
        $this->assertSame(0770, $this->mode($open));
        $this->assertSame(0750, $this->mode($setuid));
        $this->assertSame(0644, $this->mode($hard), 'hard-linked files stay untouched');

        clearstatcache();
        $before = lstat($secret)['ctime'];
        sleep(1);
        \pmssUserPermissionsModeApply($this->pmssCurrentOwner(), $home, posix_geteuid(), $config, 0770, true, true);
        clearstatcache();
        $this->assertSame($before, lstat($secret)['ctime'], 'a second strip-only pass changes nothing');
        $this->assertSame(0, $GLOBALS['PMSS_USER_PERMISSIONS_FAILED_COUNT'] ?? 0);
    }

    public function testPluginLaunchersRecoverAfterWebExecStrip(): void
    {
        $home = $this->pmssEnsureDir($this->tempDir.'/home');
        $thisUser = 'fixtur01';
        $prefix = "/home/{$thisUser}";
        // Load only the trusted policy, never the root-run utility.
        require_once $this->pmssRepoPath('scripts/lib/user/permissionsPolicy.php');
        [$chmodItems] = \pmssUserPermissionsPolicy($thisUser,
            array_fill_keys(['normal', 'local', 'ingress', 'ingressLocal'], '/fixture/unused'));

        $helpers = [];
        foreach (['create', 'erasedata', 'unpack'] as $plugin) {
            $paths = glob($this->pmssRepoPath('etc/skel/www/rutorrent/plugins/'.$plugin.'/*.sh'));
            $this->assertTrue(is_array($paths) && count($paths) > 0);
            foreach ($paths as $path) {
                $helpers[] = $this->file($home.'/www/rutorrent/plugins/'.$plugin.'/'.basename($path), 0640);
            }
        }
        $data = $this->file($home.'/www/rutorrent/plugins/create/data.js', 0640);
        $custom = $this->file($home.'/www/rutorrent/plugins/create/custom.sh', 0640);
        // Starting at stripped modes also covers already-affected homes; repeat for convergence.
        for ($pass = 0; $pass < 2; ++$pass) {
            foreach ($chmodItems as $item) {
                if (strpos($item[0], $prefix.'/www/') !== 0) {
                    continue;
                }
                \pmssUserPermissionsModeApply(
                    $this->pmssCurrentOwner(),
                    $home,
                    posix_geteuid(),
                    $home.substr($item[0], strlen($prefix)),
                    $item[1],
                    $item[2] ?? false,
                    $item[3] ?? false
                );
            }
            foreach ($helpers as $helper) {
                $this->assertSame(0750, $this->mode($helper), basename($helper).' must be executable');
            }
            $this->assertSame(0640, $this->mode($data));
            $this->assertSame(0640, $this->mode($custom), 'unlisted shell files stay non-executable');
        }
        $this->assertSame(0, $GLOBALS['PMSS_USER_PERMISSIONS_FAILED_COUNT'] ?? 0);
    }

    public function testStripSymbolicNamesExactlyTheClearedBits(): void
    {
        $this->assertSame('u-s,g-s,o-rwx', \pmssUserPermissionsModeStripSymbolic(06007));
        $this->assertSame('', \pmssUserPermissionsModeStripSymbolic(0));
        $this->assertSame('g-w,o-rwx', \pmssUserPermissionsModeStripSymbolic(0027));
    }

    public function testAccountOwnedTreeIsNormalisedWithoutFollowingLinks(): void
    {
        $home = $this->pmssEnsureDir($this->tempDir.'/home');
        $outside = $this->file($this->tempDir.'/outside/state', 0600);
        $config = $this->pmssEnsureDir($home.'/.config');
        $this->assertTrue(chmod($config, 0700));
        $file = $this->file($config.'/app/settings', 0600);
        $this->pmssCreateSymlinkOrSkip($outside, $config.'/linked');
        $this->pmssCreateSymlinkOrSkip(dirname($outside), $config.'/linkeddir');
        $outsideDirMode = $this->mode(dirname($outside));

        \pmssUserPermissionsModeApply($this->pmssCurrentOwner(), $home, posix_geteuid(), $config, 0770, true);

        $this->assertSame(0770, $this->mode($config));
        $this->assertSame(0770, $this->mode($config.'/app'));
        $this->assertSame(0770, $this->mode($file));
        $this->assertSame(0600, $this->mode($outside));
        $this->assertSame($outsideDirMode, $this->mode(dirname($outside)));
        $this->assertTrue(is_link($config.'/linked'));
        $this->assertSame(0, $GLOBALS['PMSS_USER_PERMISSIONS_FAILED_COUNT'] ?? 0);
    }

    public function testModeChangesRunOnlyAsTheAccountThatOwnsTheHome(): void
    {
        // The caller is neither root nor the account (both identities are set inside the fixture, so this runs for any
        // user): nothing is started and the miss is reported.
        $home = $this->pmssEnsureDir($this->tempDir.'/home');
        $file = $this->file($home.'/.viminfo', 0600);
        $script = $this->pmssLibraryFixture('ModeAccountFixture',
            ['scripts/lib/lighttpd/accountPath.php', 'scripts/lib/user/permissionsApply.php'], <<<'PHP'
function posix_getpwnam($name) { return ['name' => $name, 'uid' => 64321, 'gid' => 64321, 'dir' => $GLOBALS['home']]; }
function posix_geteuid() { return 1234; }
function fileowner($path) { return 64321; }
function proc_open(...$arguments) { $GLOBALS['launched'] = true; return false; }
PHP
            .'$GLOBALS["home"] = '.var_export($home, true).';')
            .'pmssUserPermissionsModeApply("fixtur02", $GLOBALS["home"], 64321, '.var_export($file, true).', 0640);'
            .'echo json_encode([$GLOBALS["PMSS_USER_PERMISSIONS_FAILED_COUNT"] ?? 0, $GLOBALS["PMSS_USER_PERMISSIONS_FIRST_FAILED_COMMAND"] ?? "", $GLOBALS["launched"] ?? false]);';
        [$failed, $command, $launched] = $this->pmssRunInlinePhpJson($script);

        $this->assertSame(0600, $this->mode($file));
        $this->assertSame(1, $failed);
        $this->assertFalse($launched, 'No process is started for an account the caller is not');
        $this->assertStringContainsString('(as fixtur02)', $command);
    }

    public function testFinalLinkAndLinkedDirectoryLeaveOutsideFilesUnchanged(): void
    {
        $home = $this->pmssEnsureDir($this->tempDir.'/home');
        $outside = $this->file($this->tempDir.'/outside/rutorrent/conf/config.php', 0600);
        $this->pmssCreateSymlinkOrSkip($outside, $home.'/.viminfo');
        $this->pmssCreateSymlinkOrSkip($this->tempDir.'/outside', $home.'/www');
        $outsideDirMode = $this->mode($this->tempDir.'/outside');

        foreach ([[$home.'/.viminfo', 0640], [$home.'/www/rutorrent/conf/config.php', 0754], [$home.'/www', 0750]] as [$path, $mode]) {
            \pmssUserPermissionsModeApply($this->pmssCurrentOwner(), $home, posix_geteuid(), $path, $mode);
            \pmssUserPermissionsModeApply($this->pmssCurrentOwner(), $home, posix_geteuid(), $path, $mode, true);
        }

        $this->assertSame(0600, $this->mode($outside));
        $this->assertSame($outsideDirMode, $this->mode($this->tempDir.'/outside'));
    }

    public function testOpenedFileModeAppliesOnlyToSingleLinkFilesInsideHome(): void
    {
        $home = $this->pmssEnsureDir($this->tempDir.'/home');
        $uid = posix_geteuid();
        $owner = $this->pmssCurrentOwner();
        $marker = $this->file($home.'/.quota', 0600, "100\n");
        $outside = $this->file($this->tempDir.'/outside/conf/config.php', 0600);
        $this->pmssCreateSymlinkOrSkip($this->tempDir.'/outside/conf', $home.'/conf');
        $this->pmssCreateSymlinkOrSkip($outside, $home.'/.notifyEmail');
        $this->assertTrue(link($outside, $home.'/.billingId'));

        $this->assertTrue(\pmssUserPermissionsOpenedModeSet($owner, $home, $marker, 0640, $uid));
        $this->assertSame(0640, $this->mode($marker));
        $this->assertSame("100\n", file_get_contents($marker));
        $this->assertFalse(\pmssUserPermissionsOpenedModeSet($owner, $home, $marker, 0600, $uid + 1));
        $this->assertSame(0640, $this->mode($marker));
        foreach (['/conf/config.php', '/.notifyEmail', '/.billingId', '/missing'] as $name) {
            $this->assertFalse(\pmssUserPermissionsOpenedModeSet($owner, $home, $home.$name, 0644, $uid), $name);
        }
        $this->assertSame(0600, $this->mode($outside));
    }

    public function testOpenedHandleOutsideHomeIsRefusedWhateverTheNameSays(): void
    {
        $home = $this->pmssEnsureDir($this->tempDir.'/home');
        $uid = posix_geteuid();
        $outside = $this->file($this->tempDir.'/outside/conf/config.php', 0600);
        $this->pmssCreateSymlinkOrSkip($this->tempDir.'/outside/conf', $home.'/conf');
        $inside = $this->file($home.'/.rtorrent.rc', 0600);

        // Open through the linked directory, as a find-then-open sequence would after a swap.
        $handle = fopen($home.'/conf/config.php', 'rb');
        $this->assertTrue(is_resource($handle));
        try {
            $this->assertSame(null, \pmssUserPermissionsHandleInHome($handle, $home, $uid));
        } finally {
            fclose($handle);
        }

        $handle = fopen($inside, 'rb');
        try {
            $opened = \pmssUserPermissionsHandleInHome($handle, $home, $uid);
            $this->assertTrue(is_string($opened) && \pmssUserFileOpenedPathIs($opened));
            $this->assertSame(null, \pmssUserPermissionsHandleInHome($handle, $home, $uid + 1));
            $this->assertSame(null, \pmssUserPermissionsHandleInHome($handle, $this->tempDir.'/outside', $uid));
        } finally {
            fclose($handle);
        }
        $this->assertSame(0600, $this->mode($outside));
    }

    public function testAnchoredFindReachesOnlyTheTargetThroughRealDirectories(): void
    {
        $home = $this->pmssEnsureDir($this->tempDir.'/home');
        $target = $this->file($home.'/www/rutorrent/conf/config.php', 0644);
        $sibling = $this->file($home.'/www/rutorrent/conf/other.php', 0644);
        $outside = $this->file($this->tempDir.'/outside/rutorrent/conf/config.php', 0644);
        $outsideTree = $this->file($this->tempDir.'/outside/tree/file', 0644);
        $this->pmssCreateSymlinkOrSkip($this->tempDir.'/outside', $home.'/alt');
        $this->pmssCreateSymlinkOrSkip($outside, $home.'/www/rutorrent/conf/linked.php');
        $this->pmssCreateSymlinkOrSkip($this->tempDir.'/outside/tree', $home.'/.lighttpd');
        $treeFile = $this->file($home.'/.lighttpdreal/a/b', 0644);
        $this->pmssCreateSymlinkOrSkip($this->tempDir.'/outside', $home.'/.lighttpdreal/a/up');
        $before = [$sibling => $this->mtime($sibling), $outside => $this->mtime($outside), $outsideTree => $this->mtime($outsideTree)];

        $tests = '-not -type l \( ! -type f -o -links 1 \)';
        $action = '-execdir touch -h -d @0 {} +';
        foreach ([
            [$home.'/www/rutorrent/conf/config.php', false],
            [$home.'/alt/rutorrent/conf/config.php', false],
            [$home.'/www/rutorrent/conf/linked.php', false],
            [$home.'/.lighttpd', true],
            [$home.'/.lighttpdreal/', true],
        ] as [$path, $recursive]) {
            $command = \pmssUserPermissionsAnchoredFind($home, $path, $recursive, $tests, $action);
            $this->assertTrue(is_string($command), $path);
            $this->assertStringContainsString(' -xdev -ignore_readdir_race -mindepth 1 ', $command);
            $this->assertSame(0, \pmssRun($command), $command);
        }

        $this->assertSame(0, $this->mtime($target));
        $this->assertSame(0, $this->mtime($treeFile));
        $this->assertSame(0, $this->mtime($home.'/.lighttpdreal/a'));
        foreach ($before as $path => $mtime) {
            $this->assertSame($mtime, $this->mtime($path), $path);
        }
        $this->assertTrue(is_link($home.'/alt') && is_link($home.'/.lighttpd'));
    }

    /** Recursive configured modes keep traversal and identity guards in both mode policies. */
    public function testRecursiveModeCommandsStayOnTheirStartingFilesystem(): void
    {
        $script = $this->pmssLibraryFixture('PermissionModeWalkFixture', 'scripts/lib/user/permissionsApply.php', <<<'PHP'
function lstat($path) { return false; }
function pmssPathShellTargetPaths($path) { return [$path]; }
function pmssAccountPathRun($user, $home, $paths, $command, $input, $timeout, &$timedOut, &$failure) {
    $GLOBALS['commands'][] = $command; return true;
}
PHP
        ).<<<'PHP'
foreach ([[false, false], [true, false], [true, true]] as [$recursive, $strip]) {
    pmssUserPermissionsModeApply('fixtur01', '/home/fixtur01', 1001, '/home/fixtur01/.config', 0770, $recursive, $strip);
}
echo json_encode($GLOBALS['commands']);
PHP;
        [$single, $recursive, $strip] = $this->pmssRunInlinePhpJson($script);
        $this->assertStringContainsString(' -maxdepth 0 -uid 1001 ', $single);
        foreach ([$recursive, $strip] as $command) {
            $this->assertStringContainsAllStrings([' -xdev -ignore_readdir_race -type d -not -uid 1001 -prune -o -uid 1001 ',
                '-not -type l \( ! -type f -o -links 1 \)'], $command);
        }
        $this->assertStringContainsString('-not -perm 0770 -exec chmod 0770 {} +', $recursive);
        $this->assertStringContainsString('-perm /6007 -exec chmod u-s,g-s,o-rwx {} +', $strip);
    }

    public function testAnchoredFindRejectsPathsItCannotPlace(): void
    {
        $home = $this->pmssEnsureDir($this->tempDir.'/home');
        foreach ([$this->tempDir.'/elsewhere', $home.'/../x', $home.'/a/./b', $home.'//a', $home.'x/a', "{$home}/a\0b"] as $path) {
            $this->assertSame(null, \pmssUserPermissionsAnchoredFind($home, $path, false, '-true', '-true'), $path);
        }
        $this->assertStringContainsString(' -maxdepth 0 ', (string) \pmssUserPermissionsAnchoredFind($home, $home.'/', false, '-true', '-true'));
    }

    public function testOwnerApplyRunsChownInsideTheHeldDirectory(): void
    {
        $home = $this->pmssEnsureDir($this->tempDir.'/home');
        $file = $this->file($home.'/.lighttpd/.htpasswd', 0640);
        $spec = posix_geteuid().':'.posix_getegid();

        \pmssUserPermissionsOwnerApply($home, $file, $spec);
        \pmssUserPermissionsOwnerApply($home, $home.'/.lighttpd', $spec, '-true', true);
        \pmssUserPermissionsOwnerApply($home, $home, $spec);
        \pmssUserPermissionsOwnerApply($home, $home.'/missing/entry', $spec);

        $this->assertSame(0, $GLOBALS['PMSS_USER_PERMISSIONS_FAILED_COUNT'] ?? 0);
        $this->assertSame(posix_geteuid(), fileowner($file));
    }

    public function testOpenedGroupSetNeverAdoptsAFileOwnedBySomeoneElse(): void
    {
        $home = $this->pmssEnsureDir($this->tempDir.'/home');
        $uid = posix_geteuid();
        $owner = $this->pmssCurrentOwner();
        $group = posix_getgrgid(posix_getegid());
        if (!is_array($group)) {
            throw new SkipTest('current group has no name');
        }
        $file = $this->file($home.'/.notifyEmail', 0640, "elsewhere@example.test\n");
        $outside = $this->file($this->tempDir.'/outside/.quota', 0600);
        $this->pmssCreateSymlinkOrSkip($outside, $home.'/.quota');

        // A file swapped in after the lstat gate has the wrong owner; nothing changes on it.
        $this->assertFalse(\pmssUserPermissionsOpenedGroupSet($owner, $home, $file, $group['name'], $uid + 1));
        $this->assertSame($uid, fileowner($file));
        $this->assertSame(0, $GLOBALS['PMSS_USER_PERMISSIONS_FAILED_COUNT'] ?? 0);
        foreach (['/.quota', '/missing'] as $name) {
            $this->assertFalse(\pmssUserPermissionsOpenedGroupSet($owner, $home, $home.$name, $group['name'], $uid), $name);
        }

        // The expected owner gets its group set through the opened inode; content and owner stay.
        $this->assertTrue(\pmssUserPermissionsOpenedGroupSet($owner, $home, $file, $group['name'], $uid));
        $this->assertSame($uid, fileowner($file));
        $this->assertSame(posix_getegid(), filegroup($file));
        $this->assertSame("elsewhere@example.test\n", file_get_contents($file));
    }

    public function testUserPermissionsRoutesEveryRepairThroughTheCheckedObject(): void
    {
        // Run the whole convergence with the repair objects replaced by recorders: every mode and owner change goes
        // through them, in phase order, and no repair runs as a bare shell command.
        $script = $this->pmssLibraryFixture('PermissionsRoutingFixture', 'scripts/lib/user/permissions.php', <<<'PHP'
function note(...$effect) { $GLOBALS['effects'][] = $effect; }
function lstat($path) { return ['uid' => 0, 'mode' => 0100600, 'nlink' => 1]; }
function pmssUserPermissionsHomePrepare($user, $home, $ids) { note('prepare'); }
function pmssTrafficDataPaths($user) { return ['normal' => "/home/$user/.trafficData", 'local' => "/home/$user/.trafficDataLocal", 'ingress' => "/home/$user/.trafficDataIngress", 'ingressLocal' => "/home/$user/.trafficDataIngressLocal"]; }
function pmssUserRootArtifactWriters($user, $paths) { return []; }
function pmssTrafficSetImmutable($path, $on) { note('immutable', $on ? 'on' : 'off'); }
function pmssUserPermissionsOwnerWalk($user, $ids, $paths) { note('ownerWalk'); }
function pmssUserPermissionsOwnerApply($home, $path, $owner, $predicate, $recursive) { note('owner', $path, $owner); }
function pmssUserPermissionsOpenedGroupSet($user, $home, $path, $group, $uid) { note('group', $path); }
function pmssUserPermissionsAccountRun($user, $home, $paths, $command) { note('account', $command); }
function pmssUserPermissionsModeApply($user, $home, $uid, $path, $mode, $recursive = false, $strip = false) { note('mode', $path, $mode, $recursive, $strip); }
function pmssRun($command) { note('bare', $command); return 0; }
PHP
            .'$GLOBALS["effects"] = [];')
            .'pmssUserPermissionsConverge("fixtur01", "/home/fixtur01", ["uid" => 1234, "gid" => 1234]); echo json_encode($GLOBALS["effects"]);';
        $effects = $this->pmssRunInlinePhpJson($script);

        $phase = ['prepare' => 0, 'immutable' => 1, 'ownerWalk' => 2, 'owner' => 3, 'group' => 3, 'account' => 4, 'mode' => 5];
        $order = array_map(static function (array $effect) use ($phase): int {
            return $effect[0] === 'immutable' && $effect[1] === 'on' ? 6 : ($phase[$effect[0]] ?? 99);
        }, $effects);
        $sorted = $order; sort($sorted);
        $this->assertSame($sorted, $order, 'Phases run in order: prepare, immutable off, owner walk, owners, account finds, modes, immutable on');
        $this->assertSame([], array_values(array_filter($effects, static function (array $effect): bool { return $effect[0] === 'bare'; })), 'No repair runs as a bare shell command');
        $this->assertTrue(in_array(0, $order, true) && in_array(6, $order, true) && in_array(3, $order, true) && in_array(5, $order, true), 'Every phase ran');
        foreach ($effects as $effect) {
            if ($effect[0] === 'account') {
                $this->assertStringNotContainsString('-exec chown', $effect[1]);
                $this->assertStringContainsString('-xdev', $effect[1], 'Account finds stay on the home filesystem');
            }
        }
        $modes = [];
        foreach ($effects as $effect) if ($effect[0] === 'mode') $modes[$effect[1]] = array_slice($effect, 2);
        $this->assertSame([0770, true, true], $modes['/home/fixtur01/.config'], 'The account config tree is only ever tightened');
        $this->assertSame([0640, false, false], $modes['/home/fixtur01/.viminfo']);
        $this->assertSame([0754, false, false], $modes['/home/fixtur01/www/rutorrent/conf/config.php']);
        $owners = [];
        foreach ($effects as $effect) if ($effect[0] === 'owner') $owners[$effect[1]] = $effect[2];
        $this->assertSame('root:fixtur01', $owners['/home/fixtur01/.quota']);
        $this->assertSame('fixtur01:fixtur01', $owners['/home/fixtur01/data']);
    }
}
