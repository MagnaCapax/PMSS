<?php
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/lighttpd/userFileWrite.php';
require_once dirname(__DIR__, 2).'/user/integerSetting.php';
require_once dirname(__DIR__, 2).'/network/fireqos.php';
require_once __DIR__.'/../common/TestCase.php';

final class ManagedFileWriteSafetyTest extends TestCase
{
    protected function pmssTempDirFixtureArguments(): array { return ['tempDir', 'pmss-managed-file-write-']; }

    public function testPinnedPublishRejectsParentOutsideHomeAndDifferentDevice(): void
    {
        $home = $this->pmssEnsureDir($this->tempDir.'/home');
        $inside = $this->pmssEnsureDir($home.'/inside');
        $outside = $this->pmssEnsureDir($this->tempDir.'/outside');
        $stage = $this->pmssWriteFile($this->tempDir.'/stage', 'new');
        $this->pmssWriteFile($outside.'/target', 'kept');
        $device = (int) stat($stage)['dev'];
        foreach ([[$outside, $device], [$inside, $device + 1]] as $scenario) {
            $command = \pmssRootStagePublishCommand($scenario[0], $home, $stage, 'target', $scenario[1]);
            $result = $this->pmssExecShellCommand($command, [], '2>/dev/null');
            $this->assertTrue($result['rc'] !== 0);
            $this->assertSame('new', file_get_contents($stage));
        }
        $this->assertSame('kept', file_get_contents($outside.'/target'));
        $this->assertFalse(file_exists($inside.'/target'));
    }

    public function testPinnedPublishMovesOnlyIntoThePinnedHomeParent(): void
    {
        $home = $this->pmssEnsureDir($this->tempDir.'/home');
        $inside = $this->pmssEnsureDir($home.'/inside');
        $stage = $this->pmssWriteFile($this->tempDir.'/stage', 'new');
        $device = (int) stat($stage)['dev'];
        $command = \pmssRootStagePublishCommand($inside, $home, $stage, 'target', $device);
        $result = $this->pmssExecShellCommand($command, [], '2>/dev/null');
        $this->assertSame(0, $result['rc']);
        $this->assertSame('new', file_get_contents($inside.'/target'));
        $this->assertFalse(file_exists($stage));
    }

    public function testRootStagePublishesOwnerModeAndRejectsLinkedTargets(): void
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            throw new SkipTest('Root-only staging fixture');
        }
        $account = posix_getpwnam('nobody');
        $group = is_array($account) ? posix_getgrgid($account['gid']) : false;
        if (!is_array($account) || !is_array($group)) throw new SkipTest('Fixture account unavailable');
        $this->pmssWithEnv(['PMSS_HOME_DIR' => $this->tempDir], function () use ($account, $group): void {
            $home = $this->pmssEnsureDir($this->tempDir.'/nobody');
            chown($home, $account['uid']);
            $inside = $this->pmssEnsureDir($home.'/inside');
            chown($inside, $account['uid']);
            $outside = $this->pmssWriteFile($this->tempDir.'/outside', 'kept');
            chmod($outside, 0600);
            $before = lstat($outside);
            $this->assertTrue(\pmssRootStageFileWrite($inside.'/managed', 'payload', $group['name'], 0640));
            $managed = lstat($inside.'/managed');
            $this->pmssAssertArraySubsetSame(['uid' => 0, 'gid' => $account['gid']], $managed);
            $this->assertSame(0640, $managed['mode'] & 0777);
            $this->assertSame('payload', file_get_contents($inside.'/managed'));
            $integerPath = $home.'/.trafficLimit';
            $this->assertTrue(\pmssRootStageFileWrite($integerPath, '1', $group['name'], 0640));
            $this->assertTrue(\pmssIntegerSettingFileWrite($integerPath, 2));
            $integer = lstat($integerPath);
            $this->assertSame([0, $account['gid'], 0640, '2'],
                [$integer['uid'], $integer['gid'], $integer['mode'] & 0777, file_get_contents($integerPath)]);
            $throttle = $home.'/.throttle';
            $this->assertTrue(\pmssIntegerSettingFileWrite($throttle, 25));
            $throttleStat = lstat($throttle);
            $this->assertSame(0, $throttleStat['uid']);
            $this->assertSame(0, ($throttleStat['mode'] & 0777) & 0022);
            $state = $this->pmssEnsureDir($this->tempDir.'/traffic-limits');
            $this->pmssWriteFile($state.'/nobody.enabled', '1');
            $this->pmssWithEnv(['PMSS_TRAFFIC_LIMIT_STATE_DIR' => $state], function (): void {
                $caps = \networkFireqosUserCaps(['throttle' => ['max' => 100]], ['nobody']);
                $this->assertSame(25, $caps['nobody']['cap']);
            });
            $accountOwned = $home.'/.account-setting';
            $this->pmssWriteFile($accountOwned, '1');
            chown($accountOwned, $account['uid']);
            chmod($accountOwned, 0600);
            clearstatcache(true, $accountOwned);
            $this->assertTrue(\pmssIntegerSettingFileWrite($accountOwned, 3));
            $this->assertSame($account['uid'], lstat($accountOwned)['uid']);
            $this->assertSame(0600, lstat($accountOwned)['mode'] & 0777);
            symlink($outside, $inside.'/linked');
            $this->assertFalse(\pmssRootStageFileWrite($inside.'/linked', 'new', $group['name'], 0640));
            symlink($inside, $home.'/linked-parent');
            $this->assertFalse(\pmssRootStageFileWrite($home.'/linked-parent/managed', 'new', $group['name'], 0640));
            $outsideDir = $this->pmssEnsureDir($this->tempDir.'/outside-dir/deeper');
            symlink(dirname($outsideDir), $inside.'/linked-intermediate');
            $this->assertFalse(\pmssRootStageFileWrite($inside.'/linked-intermediate/deeper/managed',
                'new', $group['name'], 0640));
            $this->assertFalse(file_exists($outsideDir.'/managed'));
            $this->assertFalse(\pmssRootStageImmutableSet($inside.'/managed',
                ['dev' => $managed['dev'], 'ino' => $managed['ino'] + 1], true));
            $this->assertSame('payload', file_get_contents($inside.'/managed'));
            $this->pmssAssertPathOwnerAndModeSame($before, $outside);
            $this->assertSame('kept', file_get_contents($outside));
            $this->assertSame([], glob($this->tempDir.'/.pmss-root-stage-*'));
        });
    }

    public function testRootStageSweepRemovesOnlyOldEmptyPrivateDirectories(): void
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            throw new SkipTest('Root-only staging fixture');
        }
        $old = $this->pmssEnsureDir($this->tempDir.'/.pmss-root-stage-old', 0700);
        $nonempty = $this->pmssEnsureDir($this->tempDir.'/.pmss-root-stage-nonempty', 0700);
        $fresh = $this->pmssEnsureDir($this->tempDir.'/.pmss-root-stage-fresh', 0700);
        $wrongMode = $this->pmssEnsureDir($this->tempDir.'/.pmss-root-stage-mode', 0755);
        $this->pmssWriteFile($nonempty.'/file', 'kept');
        foreach ([$old, $nonempty, $wrongMode] as $path) touch($path, time() - 7200);
        \pmssRootStageSweep($this->tempDir);
        $this->assertFalse(file_exists($old));
        foreach ([$nonempty, $fresh, $wrongMode] as $path) $this->assertTrue(is_dir($path));
    }

    /** A publisher killed after staging leaves one `file`; only that exact aged root-owned shape is reclaimed. */
    public function testRootStageSweepReclaimsOnlyAnAgedRootOwnedLeftoverFile(): void
    {
        $old = time() - 7200;
        // A stage directory holding the given entries (null content = a subdirectory), each side back-dated unless fresh.
        $stage = function (string $name, array $files, int $mode = 0700, bool $ageEntries = true, bool $ageDir = true) use ($old): string {
            $dir = $this->pmssEnsureDir($this->tempDir.'/.pmss-root-stage-'.$name, $mode);
            foreach ($files as $entry => $content) {
                if ($content === null) {
                    $this->pmssEnsureDir($dir.'/'.$entry);
                } else {
                    $this->pmssWriteFile($dir.'/'.$entry, $content);
                }
                if ($ageEntries) touch($dir.'/'.$entry, $old);
            }
            // Creating entries refreshed the directory time, so back-date it last.
            if ($ageDir) touch($dir, $old);
            return $dir;
        };
        $removed = [
            'empty' => $stage('empty', []),
            'leftover' => $stage('leftover', ['file' => 'staged-12']),
        ];
        $kept = [
            'freshfile' => $stage('freshfile', ['file' => 'x'], 0700, false, true),
            'freshdir' => $stage('freshdir', ['file' => 'x'], 0700, true, false),
            'wrongmode' => $stage('wrongmode', ['file' => 'x'], 0755),
            'extra' => $stage('extra', ['file' => 'x', 'extra' => 'y']),
            'othername' => $stage('othername', ['other' => 'x']),
            'dirfile' => $stage('dirfile', ['file' => null]),
            'hardlink' => $stage('hardlink', ['file' => 'x']),
            'foreignfile' => $stage('foreignfile', ['file' => 'x']),
            'foreigndir' => $stage('foreigndir', ['file' => 'x']),
            'symlink' => $stage('symlink', []),
        ];
        // A second name for the staged file gives it two links.
        $this->assertTrue(link($kept['hardlink'].'/file', $this->tempDir.'/second-name'));
        // The link target lies outside every stage; the link itself is back-dated, so only its type can keep it.
        $outside = $this->pmssWriteFile($this->tempDir.'/outside-target', 'outside');
        $this->assertTrue(symlink($outside, $kept['symlink'].'/file'));
        $this->assertSame(0, $this->pmssExecArgvCommand(['touch', '-h', '-d', '@'.$old, $kept['symlink'].'/file'])['rc']);
        touch($kept['symlink'], $old);

        // The fixture runs unprivileged: the child reports uid 0 for every object but the two named foreign ones.
        $script = <<<'PHP'
namespace RootStageSweepFixture;
function lstat($path) {
    $stat = \lstat($path);
    if (is_array($stat)) $stat['uid'] = in_array($path, $GLOBALS['foreign'], true) ? 1234 : 0;
    return $stat;
}
function error_log($message) { $GLOBALS['log'][] = $message; return true; }
PHP;
        $script .= '$GLOBALS["foreign"] = '.var_export([$kept['foreignfile'].'/file', $kept['foreigndir']], true).'; $GLOBALS["log"] = [];';
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/lighttpd/rootStage.php', 'RootStageSweepFixture');
        $script .= 'pmssRootStageSweep('.var_export($this->tempDir, true).'); pmssRootStageSweep('.var_export($this->tempDir, true).');'
            .'echo json_encode($GLOBALS["log"]);';
        $log = $this->pmssRunInlinePhpJson($script);

        foreach ($removed as $label => $dir) $this->assertFalse(file_exists($dir), $label.' must be reclaimed');
        foreach ($kept as $label => $dir) $this->assertTrue(is_dir($dir), $label.' must be kept');
        foreach (['freshfile', 'freshdir', 'hardlink', 'foreignfile', 'foreigndir'] as $label) {
            $this->assertSame('x', file_get_contents($kept[$label].'/file'), $label);
        }
        $this->assertSame('y', file_get_contents($kept['extra'].'/extra'));
        $this->assertTrue(is_link($kept['symlink'].'/file'));
        $this->assertSame('outside', file_get_contents($outside));
        $this->assertTrue(is_dir($kept['dirfile'].'/file'));
        // One log line, for the one removed file, naming the stage and size and nothing about any account.
        $this->assertSame(['Removed leftover staged file (9 bytes) from root stage .pmss-root-stage-leftover'], $log);
    }

    public function testEnsureSafeDirTightensAnExistingDirectoryMode(): void
    {
        $path = $this->pmssMakeTempDir('pmss-safe-dir-existing-', 0755);
        chmod($path, 0755);

        $this->assertTrue(\pmssEnsureSafeDir($path, 0751));
        clearstatcache(true, $path);
        $this->assertEquals(0751, fileperms($path) & 0777, 'an existing directory must get the requested mode, not keep its old one');
    }

    public function testNginxUsersDirectoryModeIsAppliedEveryRun(): void
    {
        $this->pmssAssertRepoFileContainsString('scripts/lib/nginxConfig/setup.php', "pmssEnsureSafeDir('/etc/nginx/users', 0751)", 'nginx users directory mode must be applied on existing hosts too');
    }

    public function testEnsureSafeDirReportsModeFailure(): void
    {
        $root = $this->pmssMakeTempDir('pmss-safe-dir-');
        $library = $this->pmssInlinePhpLibraryInNamespace('scripts/lib/lighttpd/userFileWrite.php', 'SafeDirModeFixture', \PMSS_USER_FILE_MODULES);
        $result = $this->pmssRunInlinePhpJson(<<<'PHP'
namespace SafeDirModeFixture;
function chmod($path, $mode) {
    return $GLOBALS['failMode'] ? false : \chmod($path, $mode);
}
PHP
            .$library.'$path = '.var_export($root.'/state', true).';'.<<<'PHP'
$GLOBALS['failMode'] = true;
$failed = pmssEnsureSafeDir($path, 0700);
$GLOBALS['failMode'] = false;
$succeeded = pmssEnsureSafeDir($path, 0700);
\clearstatcache(true, $path);
echo json_encode([$failed, $succeeded, \is_dir($path), \fileperms($path) & 0777]);
PHP
        );

        $this->assertSame([false, true, true, 0700], $result);
    }

    public function testImmutableToggleRejectsNulPathBeforeFilesystemProbe(): void
    {
        \pmssManagedFileImmutableSet($this->tempDir."/bad\0file", true);

        $this->assertTrue(true, 'NUL path should be rejected before filesystem calls throw');
    }

    public function testSerializedTargetRejectsNulPathBeforeImmutableToggle(): void
    {
        $failures = [];

        $ok = \pmssManagedSerializedTargetsWrite('payload', [
            [$this->tempDir."/bad\0state", 'root', 0640, true],
        ], $this->pmssMakeArrayLogger($failures));

        $this->assertFalse($ok);
        $this->assertSame(['(invalid target)'], $failures);
    }

    public function testSerializedTargetRejectsMalformedTupleWithoutWriting(): void
    {
        $path = $this->tempDir.'/state.dat';
        $failures = [];

        $ok = \pmssManagedSerializedTargetsWrite('payload', [
            [$path],
        ], $this->pmssMakeArrayLogger($failures));

        $this->assertFalse($ok);
        $this->assertSame([$path], $failures);
        $this->assertFalse(file_exists($path));
    }

    public function testSerializedTargetStillWritesValidTarget(): void
    {
        $path = $this->tempDir.'/state.dat';
        $failures = [];

        $ok = \pmssManagedSerializedTargetsWrite('payload', [
            [$path, 'root', 0640, false],
        ], $this->pmssMakeArrayLogger($failures));

        $this->assertTrue($ok);
        $this->assertSame([], $failures);
        $this->assertSame('payload', (string) file_get_contents($path));
    }

    public function testSerializedTargetsKeepOrderedPartialSuccessAndFailureLabels(): void
    {
        $first = $this->tempDir.'/first';
        $last = $this->tempDir.'/last';
        $linked = $this->tempDir.'/linked';
        $outside = $this->pmssWriteFile($this->tempDir.'/outside', 'kept');
        $this->pmssCreateSymlinkOrSkip($outside, $linked);
        $payload = serialize(['raw' => ['month' => 0.0], 'binary' => "\0\xff"]);
        $failures = [];
        $ok = \pmssManagedSerializedTargetsWrite($payload, [
            [$first, 'root', 0640, false],
            null,
            [$linked, 'root', 0640, false],
            [$this->tempDir."/bad\0path", 'root', 0640, true],
            [$this->tempDir.'/missing/state', 'root', 0600, false],
            [$last, 'root', '384', false],
        ], static function (string $path) use (&$failures, $first, $last, $payload): void {
            $failures[] = [$path, file_get_contents($first) === $payload, file_exists($last)];
        });

        $this->assertFalse($ok);
        $this->assertSame([
            ['(invalid target)', true, false], [$linked, true, false],
            ['(invalid target)', true, false], [$this->tempDir.'/missing/state', true, false],
        ], $failures);
        $this->assertSame([$payload, $payload, 'kept'], array_map('file_get_contents', [$first, $last, $outside]));
        $this->assertSame([0640, 0600], [fileperms($first) & 0777, fileperms($last) & 0777]);
        $this->assertTrue(\pmssManagedSerializedTargetsWrite($payload, [], static function (): void {}));
    }

    public function testSerializedTargetRejectsMalformedModesBeforePublishing(): void
    {
        $path = $this->pmssWriteFile($this->tempDir.'/mode-state.dat', 'original');

        foreach (['', 'invalid', '-1', '640junk', "640\n", -1, 010000, str_repeat('9', 30)] as $mode) {
            $failures = [];
            $ok = \pmssManagedSerializedTargetsWrite('replacement', [
                [$path, 'root', $mode, false],
            ], $this->pmssMakeArrayLogger($failures));

            $this->assertFalse($ok, (string) $mode);
            $this->assertSame([$path], $failures, (string) $mode);
            $this->assertSame('original', file_get_contents($path), (string) $mode);
        }

        $this->assertSame(640, \pmssManagedSerializedTargetNormalize([$path, 'root', '640', false])[2]);
        $this->assertSame(0640, \pmssManagedSerializedTargetNormalize([$path, 'root', 0640, false])[2]);
    }

    public function testAtomicJsonPublicationFailuresPreservePreviousSnapshot(): void
    {
        foreach (['encoding', 'temp', 'false', 'zero', 'short', 'chmod', 'rename'] as $mode) {
            $result = $this->atomicJsonWriteFixture($mode);
            $this->pmssAssertArraySubsetSame([
                'result' => false, 'bytes' => 'previous snapshot', 'temporaryFiles' => [], 'exception' => null,
                'tempCalls' => $mode === 'encoding' ? 0 : 1,
            ], $result, $mode);
        }
    }

    public function testAtomicJsonPublicationExceptionsCleanTemporaryFiles(): void
    {
        foreach (['writeThrow', 'chmodThrow', 'renameThrow', 'writeError'] as $mode) {
            $result = $this->atomicJsonWriteFixture($mode);
            $this->pmssAssertArraySubsetSame([
                'result' => null, 'sameThrowable' => true, 'exception' => $mode, 'bytes' => 'previous snapshot',
                'temporaryFiles' => [],
            ], $result, $mode);
        }
    }

    public function testAtomicJsonPublicationPreservesSuccessfulBytesAndMode(): void
    {
        $result = $this->atomicJsonWriteFixture('success');
        $this->pmssAssertArraySubsetSame([
            'result' => true, 'bytes' => \pmssJsonEncodePrettyLine(['state' => 'healthy']), 'permissions' => 0644,
            'temporaryFiles' => [], 'exception' => null,
        ], $result);
    }

    private function atomicJsonWriteFixture(string $mode): array
    {
        $root = $this->pmssMakeTempDir('atomic-json-write-');
        $script = 'namespace AtomicJsonWriteFixture; require_once '.var_export(dirname(__DIR__, 2).'/testing/filesystem.php', true).'; use function pmssTestingOperationCapture;';
        $script .= $this->pmssInlinePhpAtomicPublicationShims('temp');
        $script .= \pmssTestingFunctionExport('pmssFileOpenWithUmask', 'AtomicJsonWriteFixture');
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/lighttpd/userFileWrite.php', 'AtomicJsonWriteFixture', \PMSS_USER_FILE_MODULES);
        $script .= '[$GLOBALS["mode"], $path] = '.var_export([$mode, $root.'/status.json'], true).';'.<<<'PHP'
$GLOBALS['tempCalls'] = 0;
$GLOBALS['throwable'] = $GLOBALS['mode'] === 'writeError'
    ? new \Error($GLOBALS['mode']) : new \RuntimeException($GLOBALS['mode']);
\file_put_contents($path, 'previous snapshot');
$status = ['state' => $GLOBALS['mode'] === 'encoding' ? "\xff" : 'healthy'];
[$result, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\pmssAtomicJsonFileWrite', [$path, $status, 0644]);
$exception = $caught === null ? null : $caught->getMessage();
$sameThrowable = $caught === $GLOBALS['throwable'];
clearstatcache();
echo json_encode(['result' => $result, 'exception' => $exception, 'sameThrowable' => $sameThrowable,
    'bytes' => \file_get_contents($path), 'permissions' => fileperms($path) & 0777,
    'temporaryFiles' => glob($path.'.pmss-tmp-*'), 'tempCalls' => $GLOBALS['tempCalls']]);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }
}
