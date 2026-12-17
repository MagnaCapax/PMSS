<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/environment.php';

/**
 * Safety coverage for sanitized dpkg baseline staging.
 */
class DpkgBaselineApplySafetyTest extends TestCase
{
    public function testLegacyMediaAreaDpkgPresenceStates(): void
    {
        foreach ([
            '' => false,
            '   ' => false,
            'unknown ok not-installed' => false,
            'deinstall ok config-files' => true,
            'install ok half-installed' => true,
            'install ok installed' => true,
        ] as $status => $expected) {
            $this->assertSame($expected, \pmssDpkgStatusIndicatesPresent($status), $status);
        }
    }

    public function testLegacyMediaAreaStatusQueryReachesDpkgWithItsFormat(): void
    {
        // The real command runs through sh; a stub dpkg-query answers only when it receives the literal ${Status} format.
        $root = $this->pmssMakeTempDir('pmss-mediaarea-dpkg-');
        $this->pmssWriteExecutableFile($root.'/dpkg-query', "#!/bin/sh\n"
            ."[ \"\$1 \$2 \$3\" = '-W -f=\${Status} repo-mediaarea' ] && printf 'install ok installed' && exit 0\n"
            ."echo 'dpkg-query: error in show format: may not be empty string' >&2\nexit 2\n");
        $this->pmssWithPathPrefix($root, function (): void {
            $status = \pmssRepoMediaareaDpkgStatus();
            $this->assertSame('install ok installed', $status);
            $this->assertTrue(\pmssDpkgStatusIndicatesPresent($status), 'an installed repo-mediaarea must reach the purge and hold');
        });
    }

    public function testLegacyMediaAreaPurgeAndHoldRunOnlyWhenThePackageIsPresent(): void
    {
        foreach (['install ok installed', 'install ok half-installed', 'deinstall ok config-files'] as $status) {
            $steps = $this->legacyMediaAreaPruneSteps($status);
            $this->assertSame(['Purging legacy MediaArea package', 'Holding legacy MediaArea package to block reinstalls'],
                array_values(array_intersect(array_column($steps, 0), ['Purging legacy MediaArea package', 'Holding legacy MediaArea package to block reinstalls'])), $status);
            $commands = array_column($steps, 1, 0);
            $this->assertStringContainsString('purge -y repo-mediaarea', $commands['Purging legacy MediaArea package'], $status);
            $this->assertStringContainsString('apt-mark hold repo-mediaarea', $commands['Holding legacy MediaArea package to block reinstalls'], $status);
        }
        foreach (['', '   ', 'unknown ok not-installed'] as $status) {
            $steps = array_column($this->legacyMediaAreaPruneSteps($status), 0);
            $this->assertSame([], array_values(array_intersect($steps, ['Purging legacy MediaArea package', 'Holding legacy MediaArea package to block reinstalls'])), 'status "'.$status.'"');
            // The rest of the cleanup still runs for a host that never had the package.
            $this->assertTrue(in_array('Removing cached MediaArea packages', $steps, true), 'status "'.$status.'"');
        }
    }

    /** @return array<int,array{0:string,1:string}> the steps the legacy MediaArea prune ran for a package state, with every command recorded and none run */
    private function legacyMediaAreaPruneSteps(string $dpkgStatus): array
    {
        return $this->pmssRunInlinePhpJson('namespace MediaAreaPruneFixture;'
            .'$GLOBALS["steps"] = []; $GLOBALS["status"] = '.var_export($dpkgStatus, true).';'
            .'function shell_exec($command) { return $GLOBALS["status"]; }'
            // The backup-copy cleanup reads a real apt directory; nothing is listed, so nothing can be removed.
            .'function glob($pattern, $flags = 0) { return []; }'
            .'function runStep($description, $command, $skipExitCodes = []) { $GLOBALS["steps"][] = [$description, $command]; return 0; }'
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/update/environment.php', 'MediaAreaPruneFixture')
            .'pmssPruneLegacyMediaArea(); echo json_encode($GLOBALS["steps"]);');
    }

    public function testDpkgSelectionSanitizerKeepsBaselinePolicySnapshot(): void
    {
        $available = static function (string $package): bool { return in_array($package, ['alpha', 'held'], true); };
        [$plan, $output] = $this->pmssCaptureStdout(function () use ($available): array {
            return \pmssDpkgSelectionsSanitise(['alpha', 'held HOLD', 'wireguard-dkms install', 'repo-mediaarea install', 'nzbdrone install', 'linux-image-6.1.0-1-amd64 install', 'php8.2-cli install', 'python3.11-venv install', 'missing-tool install', 'cgroup-bin install', 'bad$name install', 'purged purge'], 12, $available);
        });

        $this->pmssAssertArraySubsetSame([
            'sanitised' => ["alpha\tinstall", "held\thold", "wireguard-dkms\tdeinstall", "repo-mediaarea\tdeinstall", "purged\tpurge"],
            'warnings' => true, 'short_form_seen' => true, 'dropped_unavailable' => ['nzbdrone', 'missing-tool'],
            'dropped_obsolete' => ['wireguard-dkms', 'repo-mediaarea', 'php8.2-cli', 'python3.11-venv'],
            'dropped_kernel' => ['linux-image-6.1.0-1-amd64']], $plan);
        $this->assertStringContainsString('Invalid dpkg selection entry at line 11: bad$name install', $output);
    }

    public function testDpkgSelectionSanitizerSkipsCommentLinesWithoutWarning(): void
    {
        $available = static function (string $package): bool { return $package === 'alpha'; };
        [$plan, $output] = $this->pmssCaptureStdout(function () use ($available): array {
            return \pmssDpkgSelectionsSanitise(['# held per #436.', '  # indented note', 'alpha install', 'bad$name install'], 12, $available);
        });

        $this->assertSame(["alpha\tinstall"], $plan['sanitised']);
        $this->assertStringNotContainsString('#', $output);
        $this->assertStringContainsString('Invalid dpkg selection entry at line 4: bad$name install', $output);
    }

    public function testWriteSanitisedDpkgSelectionsTempFileWritesPayloadWhenHelperExists(): void
    {
        $this->pmssSkipUnlessFunctionExists('pmssWriteSanitisedDpkgSelectionsTempFile');

        $tmpDir = $this->pmssMakeTempDir('pmss-dpkg-stage-', 0700);
        [$path, $output] = $this->pmssCaptureStdout(function (): ?string {
            return \pmssWriteSanitisedDpkgSelectionsTempFile([
                "alpha\tinstall",
                "beta\thold",
            ]);
        }, ['TMPDIR' => $tmpDir]);

        $this->assertTrue(is_string($path) && $path !== '', 'Expected a staged dpkg baseline temp file');
        $this->assertTrue(file_exists((string) $path), 'Expected staged temp file to exist');
        $this->assertEquals('', $output, 'Successful staging should not emit warnings');
        $this->assertEquals("alpha\tinstall\nbeta\thold\n", (string) file_get_contents($path));
    }

    public function testWriteSanitisedDpkgSelectionsTempFileAppendsTrailingNewlineWhenHelperExists(): void
    {
        $this->pmssSkipUnlessFunctionExists('pmssWriteSanitisedDpkgSelectionsTempFile');

        $tmpDir = $this->pmssMakeTempDir('pmss-dpkg-newline-', 0700);
        [$path] = $this->pmssCaptureStdout(function (): ?string {
            return \pmssWriteSanitisedDpkgSelectionsTempFile(["gamma\tdeinstall"]);
        }, ['TMPDIR' => $tmpDir]);

        $payload = (string) file_get_contents((string) $path);
        $this->assertSame("\n", substr($payload, -1), 'Expected staged baseline payload to end with one newline');
    }

    public function testCreatePrivateTempDirUsesProcessTempRoot(): void
    {
        $this->pmssSkipUnlessFunctionExists('pmssCreatePrivateTempDir');

        $path = \pmssCreatePrivateTempDir('pmss-libssl-');
        $tmpDir = realpath(sys_get_temp_dir());
        $realPath = is_string($path) ? realpath($path) : false;

        $this->assertTrue(is_string($tmpDir) && $tmpDir !== '', 'Expected process temp root to resolve');
        $this->assertTrue(is_string($realPath) && is_dir($realPath), 'Expected private temp directory to exist');
        $this->assertSame($tmpDir.'/', substr((string) $realPath, 0, strlen($tmpDir) + 1));
        $this->assertEquals(0700, fileperms((string) $path) & 0777);

        @rmdir((string) $path);
    }

    public function testCreatePrivateTempFileUsesProcessTempRoot(): void
    {
        $this->pmssSkipUnlessFunctionExists('pmssCreatePrivateTempFile');

        $path = \pmssCreatePrivateTempFile('pmss-file-');
        $tmpDir = realpath(sys_get_temp_dir());
        $realPath = is_string($path) ? realpath($path) : false;

        $this->assertTrue(is_string($tmpDir) && $tmpDir !== '', 'Expected process temp root to resolve');
        $this->assertTrue(is_string($realPath) && is_file($realPath), 'Expected private temp file to exist');
        $this->assertSame($tmpDir.'/', substr((string) $realPath, 0, strlen($tmpDir) + 1));

        @unlink((string) $path);
    }

    public function testCreatePrivateTempDirRejectsUnsafePrefixesBeforeTempnam(): void
    {
        $this->pmssSkipUnlessFunctionExists('pmssCreatePrivateTempDir');

        foreach (['', '../pmss', '/pmss', '.pmss', "pmss\nstage"] as $prefix) {
            [$path, $output] = $this->pmssCaptureStdout(function () use ($prefix): ?string {
                return \pmssCreatePrivateTempDir($prefix);
            });

            $this->assertSame(null, $path);
            $this->assertStringContainsString('Refusing private temporary directory with unsafe prefix', $output);
        }
    }

    public function testPrivateTempDirRealpathAcceptsOwnedPrefixUnderTempRoot(): void
    {
        $this->pmssSkipUnlessFunctionExists('pmssPrivateTempDirRealpath');

        $ownedDir = \pmssCreatePrivateTempDir('pmss-libssl-');
        $this->assertTrue(is_string($ownedDir));
        [$resolved, $output] = $this->pmssCaptureStdout(function () use ($ownedDir): ?string {
            return \pmssPrivateTempDirRealpath($ownedDir, 'pmss-libssl-');
        });

        $this->assertSame(realpath($ownedDir), $resolved);
        $this->assertEquals('', $output, 'Expected accepted private temp directory to stay quiet');
    }

    public function testPrivateTempDirRealpathRejectsWrongPrefixUnderTempRoot(): void
    {
        $this->pmssSkipUnlessFunctionExists('pmssPrivateTempDirRealpath');

        $tmpDir = $this->pmssMakeTempDir('pmss-private-reject-root-', 0700);
        $wrongDir = $tmpDir.'/other-cache';
        @mkdir($wrongDir, 0700);
        [$resolved, $output] = $this->pmssCaptureStdout(function () use ($wrongDir): ?string {
            return \pmssPrivateTempDirRealpath($wrongDir, 'pmss-libssl-');
        }, ['TMPDIR' => $tmpDir]);

        $this->assertSame(null, $resolved);
        $this->assertStringContainsString('Refusing temporary directory cleanup outside PMSS temp scope', $output);
    }

    public function testPrivateTempDirRealpathRejectsUnsafePrefixBeforeScopeMatch(): void
    {
        $this->pmssSkipUnlessFunctionExists('pmssPrivateTempDirRealpath');

        $tmpDir = $this->pmssMakeTempDir('pmss-private-prefix-root-', 0700);
        $ownedDir = $tmpDir.'/pmss-libssl-owned';
        @mkdir($ownedDir, 0700);
        [$resolved, $output] = $this->pmssCaptureStdout(function () use ($ownedDir): ?string {
            return \pmssPrivateTempDirRealpath($ownedDir, '../pmss-libssl-');
        }, ['TMPDIR' => $tmpDir]);

        $this->assertSame(null, $resolved);
        $this->assertStringContainsString('Refusing temporary directory cleanup for unsafe prefix', $output);
    }

    public function testRemovePrivateTempDirRejectsWrongPrefixBeforeRunStep(): void
    {
        $this->pmssSkipUnlessFunctionExists('pmssRemovePrivateTempDir');

        $tmpDir = $this->pmssMakeTempDir('pmss-private-cleanup-root-', 0700);
        $wrongDir = $tmpDir.'/other-cache';
        @mkdir($wrongDir, 0700);
        $this->pmssResetRuntimeProfile();
        [$result, $output] = $this->pmssCaptureStdout(function () use ($wrongDir): int {
            return \pmssRemovePrivateTempDir($wrongDir, 'pmss-libssl-', 'Cleaning unit-test temp dir');
        }, ['TMPDIR' => $tmpDir, 'PMSS_DRY_RUN' => '1']);

        $this->assertSame(1, $result);
        $this->assertStringContainsString('Refusing temporary directory cleanup outside PMSS temp scope', $output);
        $this->assertSame(null, $this->pmssFindProfileCommand('Cleaning unit-test temp dir'));
    }

    public function testWriteSanitisedDpkgSelectionsTempFileFailsClosedWhenTmpdirIsNotADirectory(): void
    {
        // PHP reads TMPDIR once per process, so each case runs in its own process: no staging directory exists, so no path is returned.
        $plainFile = $this->pmssMakeReadableTempPath('pmss-dpkg-blocked-', 'tmpdir');
        foreach ([$plainFile, $plainFile.'-missing'] as $tmpdir) {
            $result = $this->stagingRun($tmpdir, 'ob_start(); $path = pmssWriteSanitisedDpkgSelectionsTempFile(["delta\tinstall"]); '
                .'echo json_encode(["path" => $path, "output" => ob_get_clean()]);');
            $this->assertSame(null, $result['path'], $tmpdir);
            $this->assertStringContainsString('Unable to create temporary file for sanitized dpkg selections baseline', $result['output']);
        }
    }

    public function testApplyDpkgSelectionsRefusesWhenTheSanitizedBaselineCannotBeStaged(): void
    {
        // The raw baseline is never applied in its place: no set-selections and no install step is started.
        $result = $this->stagingRun($this->pmssMakeReadableTempPath('pmss-dpkg-apply-fail-', 'tmpdir'),
            'ob_start(); $result = pmssApplyDpkgSelections(12, true); $output = ob_get_clean();'
            .'$steps = array_map(static function ($entry) { return (string) ($entry["description"] ?? ""); }, $GLOBALS["PMSS_PROFILE"] ?? []);'
            .'echo json_encode(["result" => $result, "output" => $output, "steps" => $steps]);');
        $this->assertSame(false, $result['result']);
        $this->assertStringContainsString('Refusing to apply raw dpkg selections baseline after sanitized baseline staging failed', $result['output']);
        foreach ($result['steps'] as $step) {
            $this->assertFalse(strpos($step, 'Applying dpkg selection baseline') !== false || strpos($step, 'Installing packages from selection baseline') !== false, $step);
        }
    }

    /** Run PHP code against the dpkg baseline helpers in a fresh process with TMPDIR set, in dry-run mode. */
    private function stagingRun(string $tmpdir, string $body): array
    {
        return $this->pmssRunInlinePhpJson('require_once '.var_export(dirname(__DIR__, 2).'/update/environment.php', true).'; '.$body,
            ['TMPDIR' => $tmpdir, 'PMSS_DRY_RUN' => '1']);
    }

    public function testApplyDpkgSelectionsDryRunProfilesCommandsAndCleansTempFile(): void
    {
        $tmpDir = $this->pmssMakeTempDir('pmss-dpkg-apply-ok-', 0700);
        $this->pmssResetRuntimeProfile();
        [$result] = $this->pmssCaptureStdout(function (): bool {
            return \pmssApplyDpkgSelections(12, true);
        }, ['TMPDIR' => $tmpDir, 'PMSS_DRY_RUN' => '1']);
        $applyCommand = $this->pmssFindProfileCommand('Applying dpkg selection baseline');
        $installCommand = $this->pmssFindProfileCommand('Installing packages from selection baseline');

        $matches = [];
        $this->assertTrue($result, 'Expected dry-run dpkg baseline application to succeed when staging works');
        $this->assertTrue(
            is_string($applyCommand)
            && strpos($applyCommand, 'dpkg --set-selections < ') !== false
            && preg_match("/< '([^']+)'$/", $applyCommand, $matches) === 1,
            'Expected staged dpkg baseline command to reference a temporary file'
        );
        $this->assertEquals(\aptCmd('dselect-upgrade -y'), $installCommand);
        $this->assertFalse(file_exists($matches[1]), 'Expected staged dpkg baseline temp file to be cleaned up');
    }
}
