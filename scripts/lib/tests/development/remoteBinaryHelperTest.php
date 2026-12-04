<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/apps/remoteBinary.php';

class RemoteBinaryHelperTest extends TestCase
{
    public function testChecksumRejectsMalformedPathsAndPreservesValidReads(): void
    {
        $root = $this->pmssMakeTempDir('pmss-checksum-path-');
        $path = $this->pmssWriteRelativeFile($root, 'artifact with spaces', 'payload');
        // Existing prefixes must not be hashed after dropping malformed bytes.
        foreach (['', "\0", "\0".$path, $path."\0", $path."\0suffix", $root."\0/other"] as $invalid) {
            $this->assertSame('', \pmssPinnedRemoteChecksum($invalid));
        }
        $this->assertSame('', \pmssPinnedRemoteChecksum($root.'/missing'));
        $this->assertSame('', \pmssPinnedRemoteChecksum($root));
        $this->assertSame(hash('sha256', 'payload'), \pmssPinnedRemoteChecksum($path));
        symlink($path, $root.'/link');
        $this->assertSame(hash('sha256', 'payload'), \pmssPinnedRemoteChecksum($root.'/link'));
        $this->pmssWriteFile($path, '');
        $this->assertSame(hash('sha256', ''), \pmssPinnedRemoteChecksum($path));
    }

    public function testPinnedVersionMatchRejectsMalformedPathsBeforeReadingMarker(): void
    {
        $root = $this->pmssMakeTempDir('pmss-version-path-');
        $binary = $this->pmssWriteRelativeFile($root, 'app with spaces', 'binary');
        $marker = $this->pmssWriteRelativeFile($root, 'version with spaces', " 1.2.3\n");
        foreach (['', "\0", "\0".$marker, $marker."\0", $marker."\0suffix", $root."\0/other"] as $invalid) {
            $this->assertFalse(\pmssPinnedRemoteVersionMatches($binary, $invalid, '1.2.3'));
            $this->assertFalse(\pmssPinnedRemoteVersionMatches($invalid, $marker, '1.2.3'));
        }
        $this->assertTrue(\pmssPinnedRemoteVersionMatches($binary, $marker, '1.2.3'));
        $this->assertFalse(\pmssPinnedRemoteVersionMatches($binary, $marker, '1.2.4'));
        $this->assertSame(" 1.2.3\n", file_get_contents($marker));
    }

    public function testPinnedVersionMatchRequiresBinaryAndUnlinkedMatchingMarker(): void
    {
        $root = $this->pmssMakeTempDir('pmss-pinned-version-');
        $binary = $root.'/app';
        $marker = $root.'/pmss-version';
        $link = $root.'/linked-marker';
        $this->assertFalse(\pmssPinnedRemoteVersionMatches($binary, $marker, '1.2.3'));
        $this->pmssWriteFile($binary, 'binary');
        $this->assertFalse(\pmssPinnedRemoteVersionMatches($binary, $marker, '1.2.3'));
        $this->assertTrue(\pmssPinnedRemoteVersionMarkerWrite($marker, '1.2.3'));
        $this->assertTrue(\pmssPinnedRemoteVersionMatches($binary, $marker, '1.2.3'));
        $this->assertFalse(\pmssPinnedRemoteVersionMatches($binary, $marker, '1.2.4'));
        symlink($marker, $link);
        $this->assertFalse(\pmssPinnedRemoteVersionMatches($binary, $link, '1.2.3'));
        unlink($binary);
        $this->assertFalse(\pmssPinnedRemoteVersionMatches($binary, $marker, '1.2.3'));
    }

    public function testStaleBinaryRemovalGuardsUnsafeAndFailedTargets(): void
    {
        $root = $this->pmssMakeTempDir('pmss-stale-binary-');
        $target = $root.'/binary';
        $link = $root.'/link';
        $directory = $root.'/directory';
        $this->pmssWriteFile($target, 'old binary');
        symlink($target, $link);
        mkdir($directory);

        $this->assertFalse(\pmssPinnedRemoteStaleBinaryRemove($link, 'test'));
        $this->assertTrue(is_link($link));
        $this->assertFalse(\pmssPinnedRemoteStaleBinaryRemove($directory, 'test'));
        $this->assertTrue(is_dir($directory));
        $this->assertFalse(\pmssPinnedRemoteStaleBinaryRemove($root.'/../escape', 'test'));
        $this->assertTrue(\pmssPinnedRemoteStaleBinaryRemove($target, 'test'));
        $this->assertFalse(file_exists($target));
        $this->assertTrue(\pmssPinnedRemoteStaleBinaryRemove($target, 'test'));
        $this->pmssWriteFile($target, 'old binary');
        $this->assertFalse(\pmssPinnedRemoteBinaryPrepareInstall($target, ['/usr/bin/printf %s current'], '/current/', 'test'));
        $this->assertTrue(file_exists($target));
        $this->assertTrue(\pmssPinnedRemoteBinaryPrepareInstall($target, ['/usr/bin/printf %s old'], '/current/', 'test'));
        $this->assertFalse(file_exists($target));
        $this->assertFalse(\pmssPinnedRemoteBinaryPrepareInstall($link, [], '/current/', 'test'));
    }

    public function testAppVersionProbeOutputReturnsStdoutForSuccessfulProbe(): void
    {
        $output = \pmssAppVersionProbeOutput('/usr/bin/printf %s '.escapeshellarg('tool version 1.2.3'), 5);

        $this->assertSame('tool version 1.2.3', $output);
    }

    public function testAppVersionProbeOutputRejectsStdoutFromFailedProbe(): void
    {
        $command = 'php -r '.escapeshellarg('fwrite(STDOUT, "tool version 1.2.3"); exit(127);');

        $this->assertSame('', \pmssAppVersionProbeOutput($command, 5));
    }

    public function testAppVersionProbeOutputReturnsStderrForFailedProbeDiagnostics(): void
    {
        $command = 'php -r '.escapeshellarg('fwrite(STDERR, "libtorrent.so.21 => not found"); exit(127);');

        $this->assertSame('libtorrent.so.21 => not found', \pmssAppVersionProbeOutput($command, 5));
    }

    public function testAppVersionProbeMatchReturnsFirstCapture(): void
    {
        $this->assertSame('1.2.3', \pmssAppVersionProbeMatch(['/usr/bin/printf %s '.escapeshellarg('tool v1.2.3')], '/v([0-9.]+)/', 1, 5));
    }

    public function testAppVersionProbeRejectsBinaryOutsideSystemPathsBeforeExecution(): void
    {
        $invocationLog = $this->pmssMakeTempFile('pmss-app-version-untrusted-');
        $binDir = $this->pmssMakeInvocationLogStub('pmss-untrusted-probe', $invocationLog, 'pmss-app-version-bin-');

        $this->pmssWithPathPrefix($binDir, function (): void {
            $this->assertSame('', \pmssAppVersionProbeOutput('pmss-untrusted-probe --version', 5));
        });

        $this->assertSame('', (string) @file_get_contents($invocationLog));
    }

    public function testAppVersionProbeSucceededPreservesTrustedProbeExitStatus(): void
    {
        $this->assertTrue(\pmssAppVersionProbeSucceeded('/usr/bin/printf %s '.escapeshellarg('probe-ok'), 5));
        $this->assertFalse(\pmssAppVersionProbeSucceeded('/usr/bin/printf %s '.escapeshellarg('probe-failed').' >&2; exit 7', 5));
    }

    public function testAppVersionProbeOutputLogsTimeouts(): void
    {
        $timeoutLog = $this->pmssMakeTempFile('pmss-app-version-timeout-');
        $output = 'not-run';
        $previousCorrelationId = $GLOBALS['PMSS_CORRELATION_ID_CACHE'] ?? null;

        try {
            $GLOBALS['PMSS_CORRELATION_ID_CACHE'] = null;
            $this->pmssWithEnv([
                'PMSS_TIMEOUT_FIRE_LOG' => $timeoutLog,
                'PMSS_CORRELATION_ID' => 'app-version-probe-test',
            ], function () use (&$output): void {
                $output = \pmssAppVersionProbeOutput('php -r '.escapeshellarg('sleep(2);'), 1);
            });
        } finally {
            $GLOBALS['PMSS_CORRELATION_ID_CACHE'] = $previousCorrelationId;
        }

        $this->assertSame('', $output);
        $data = pmssJsonLineFileLast($timeoutLog);
        $this->assertTrue(is_array($data), 'expected app probe timeout-fire JSON payload');
        $this->pmssAssertArraySubsetSame([
            'event' => 'timeout_fired', 'intended_seconds' => 1, 'exit_status' => 124,
            'signal' => 'SIGTERM', 'correlation_id' => 'app-version-probe-test',
        ], $data);
    }

    private function withFakeDownloadBody(string $body, callable $callback, array $extraEnv = array()): void
    {
        $root = $this->pmssMakeTempDir('pmss-remote-binary-', 0700);
        $binDir = $root.'/bin';
        $commandLog = $root.'/commands.log';
        $dpkgCapture = $root.'/dpkg.capture';

        $this->pmssWriteExecutableFiles($binDir, [
            'wget' => <<<'SH'
#!/bin/sh
all="$*"
out=''
while [ "$#" -gt 0 ]; do
    if [ "$1" = "-O" ]; then
        out="$2"
        shift 2
        continue
    fi
    shift
done
if [ "$out" = "" ]; then
    exit 2
fi
if [ "${PMSS_TEST_WGET_FILE:-}" != "" ]; then
    cat "${PMSS_TEST_WGET_FILE}" > "$out"
else
    printf '%s' "${PMSS_TEST_WGET_BODY}" > "$out"
fi
printf 'wget %s args=%s\n' "$out" "$all" >> "${PMSS_TEST_COMMAND_LOG}"
SH,
            'install' => <<<'SH'
#!/bin/sh
src="$3"
dest="$4"
printf 'install %s %s\n' "$src" "$dest" >> "${PMSS_TEST_COMMAND_LOG}"
if [ "${PMSS_TEST_INSTALL_MODE:-}" = "fail" ]; then
    exit 42
fi
if [ "${PMSS_TEST_INSTALL_MODE:-}" = "corrupt" ]; then
    printf 'corrupt' > "$dest"
else
    cat "$src" > "$dest"
fi
chmod 0755 "$dest" 2>/dev/null || true
SH,
            'dpkg' => <<<'SH'
#!/bin/sh
pkg="$2"
printf 'dpkg %s\n' "$pkg" >> "${PMSS_TEST_COMMAND_LOG}"
cat "$pkg" > "${PMSS_TEST_DPKG_CAPTURE}"
SH
        ]);

        $env = $this->pmssPathPrefixedEnvironment($binDir, array_merge(['PMSS_TEST_WGET_BODY' => $body], $extraEnv));
        $env['PMSS_TEST_COMMAND_LOG'] = $commandLog;
        $env['PMSS_TEST_DPKG_CAPTURE'] = $dpkgCapture;
        $sourceFile = isset($extraEnv['PMSS_TEST_WGET_FILE']) ? (string) $extraEnv['PMSS_TEST_WGET_FILE'] : '';
        $expectedSha256 = $sourceFile !== '' && is_file($sourceFile) ? (string) hash_file('sha256', $sourceFile) : hash('sha256', $body);

        $this->pmssWithEnv($env, function () use ($callback, $root, $commandLog, $dpkgCapture, $body, $expectedSha256): void {
            $callback($root, $commandLog, $dpkgCapture, $body, $expectedSha256);
        });
    }

    private function runDemoArchiveStep(
        string $expectedSha256,
        string $workDir,
        string $archiveName = 'archive.tar.gz',
        string $sourceDir = 'source',
        array $postExtractCommands = array()
    ): bool {
        return \pmssRunPinnedRemoteArchiveStep(
            'demo archive',
            'https://example.invalid/archive',
            $expectedSha256,
            $archiveName,
            $sourceDir,
            'Extracting demo archive',
            $postExtractCommands,
            $workDir
        );
    }

    public function testArtifactCallbackPreservesResultsAndOwnsTempLifetime(): void
    {
        $this->withFakeDownloadBody('payload', function ($root, $commandLog, $dpkgCapture, $body, $expectedSha256): void {
            foreach ([null, false, true, 0, 'installed', new \RuntimeException('callback failed')] as $expected) {
                $path = null;
                [$actual, $error] = \pmssTestingOperationCapture('pmssPinnedRemoteArtifactTempFileUse',
                    ['demo archive', 'https://example.invalid/archive', $expectedSha256, function (string $tmp) use (&$path, $body, $expected) {
                        $path = $tmp;
                        $this->assertSame($body, file_get_contents($tmp));
                        $this->assertSame(0600, fileperms($tmp) & 0777);
                        if ($expected instanceof \RuntimeException) throw $expected;
                        return $expected;
                    }]);
                if ($error !== null && !($error instanceof \RuntimeException)) throw $error;
                $this->assertSame($expected, $error ?? $actual);
                $this->assertTrue(is_string($path) && !file_exists($path), 'Callback temp must be removed');
            }
            $this->assertStringContainsString('wget ', $this->pmssReadFileOrEmpty($commandLog));
            // A mirror that drops packets must fail in minutes, not stall the update for wget's 20 default tries.
            $this->assertStringContainsAllStrings(['--timeout=60', '--tries=3'], $this->pmssReadFileOrEmpty($commandLog));
        });
    }

    public function testArtifactCallbackRejectsInvalidInputsBeforeDownload(): void
    {
        foreach ([
            'http url' => ['http://example.invalid/archive', null],
            'newline url' => ['https://example.invalid/archive'."\n".'next', null],
            'scheme only' => ['https://', null],
            'empty url' => ['', null],
            'bad checksum' => ['https://example.invalid/archive', 'not-a-sha256'],
        ] as $label => [$url, $checksum]) {
            $this->withFakeDownloadBody('payload', function ($root, $commandLog, $dpkgCapture, $body, $expectedSha256) use ($label, $url, $checksum): void {
                $path = \pmssPinnedRemoteArtifactTempFileUse('demo archive', $url, $checksum ?? $expectedSha256, static function () { throw new \RuntimeException('Rejected artifact reached callback'); });

                $this->assertTrue($path === null, 'Expected '.$label.' to be rejected');
                $this->assertEquals('', $this->pmssReadFileOrEmpty($commandLog), $label);
            });
        }
    }

    public function testArtifactCallbackCleansChecksumMismatchTemps(): void
    {
        $this->pmssAssertNoNewGlobMatches(sys_get_temp_dir().'/pmss-remote-bin-*', function (): void {
            $this->withFakeDownloadBody('payload', function (): void {
                $path = \pmssPinnedRemoteArtifactTempFileUse('demo archive', 'https://example.invalid/archive', str_repeat('a', 64), static function () { throw new \RuntimeException('Unverified artifact reached callback'); });

                $this->assertTrue($path === null, 'Expected checksum mismatch to reject the download');
            });
        }, 'Checksum mismatch should not leave temp files behind');
    }

    public function testArtifactCallbackDryRunPolicyAndCleanup(): void
    {
        $this->withFakeDownloadBody('payload', function ($root, $commandLog, $dpkgCapture, $body, $expectedSha256): void {
            foreach ([false, true] as $runInDryRun) {
                $result = \pmssPinnedRemoteArtifactTempFileUse('demo archive', 'https://example.invalid/archive', $expectedSha256, static function (string $tmp): string { return $tmp; }, $runInDryRun);
                $this->assertSame($runInDryRun, is_string($result));
                if ($runInDryRun) $this->assertFalse(file_exists($result));
            }
            $this->assertSame('', $this->pmssReadFileOrEmpty($commandLog));
        }, ['PMSS_DRY_RUN' => '1']);
    }

    public function testArtifactCustomDownloadPolicyRetainsLabelsPrefixesAndCleanup(): void
    {
        foreach (['pmss-ai-node-' => 'Downloading pinned Node.js runtime for AI CLI tools',
            'pmss-ai-codex-' => 'Downloading pinned Codex CLI archive',
            'pmss-remote-deb-' => 'Downloading demo package'] as $prefix => $description) {
            $this->withFakeDownloadBody('payload', function ($root, $commandLog, $dpkgCapture, $body, $sha) use ($prefix, $description): void {
                [$path, $output] = $this->pmssCaptureStdout(static function () use ($sha, $prefix, $description) {
                    return \pmssPinnedRemoteArtifactTempFileUse('demo', 'https://example.invalid/archive', $sha,
                        static function (string $path): string { return $path; }, true,
                        ['tempPrefix' => $prefix, 'downloadDescription' => $description]);
                });
                $this->assertSame(0, strpos(basename($path), $prefix));
                $this->assertFalse(file_exists($path));
                $this->assertStringContainsString($description, $output);
            }, ['PMSS_DRY_RUN' => '1']);
        }
    }

    public function testArtifactCustomMismatchLabelRetainsPackageDiagnostic(): void
    {
        $this->withFakeDownloadBody('payload', function ($root, $commandLog, $dpkgCapture, $body, $sha): void {
            [$result, $output] = $this->pmssCaptureStdout(static function () {
                return \pmssPinnedRemoteArtifactTempFileUse('demo', 'https://example.invalid/archive', str_repeat('a', 64),
                    static function () { throw new \RuntimeException('Unverified package reached callback'); }, true,
                    ['tempPrefix' => 'pmss-remote-deb-', 'downloadDescription' => 'Downloading demo package', 'artifactLabel' => ' package']);
            });
            $this->assertSame(null, $result);
            $this->assertStringContainsString('[WARN] demo package checksum mismatch; refusing install (expected '.str_repeat('a', 64).', got '.$sha.')', $output);
        });
    }

    public function testRunPinnedRemoteArchiveStepRejectsUnsafeExtractionInputsBeforeDownload(): void
    {
        $cases = [
            ['../archive.tar.gz', 'source', 'compile'],
            ['-archive.tar.gz', 'source', 'compile'],
            ['archive.tar.gz', 'source/child', 'compile'],
            ['', 'source', 'compile'],
            ['archive.tar.gz', '..', 'compile'],
            ['archive.tar.gz', '-source', 'compile'],
            ["archive\n.tar.gz", 'source', 'compile'],
            ['archive.tar.gz', "source\rname", 'compile'],
            ['archive.tar.gz', "source\tname", 'compile'],
            ['archive.tar.gz', 'source', "compile\nother"],
            ['archive.tar.gz', 'source', "compile\tother"],
            ['archive.tar.gz', 'source', ''],
            ['archive.tar.gz', 'source', 'compile/../outside'],
            ['archive.zip', 'source', 'compile'],
        ];

        foreach ($cases as $case) {
            $this->withFakeDownloadBody('payload', function ($root, $commandLog, $dpkgCapture, $body, $expectedSha256) use ($case): void {
                $workDir = $case[2] === '' ? '' : $root.'/'.$case[2];

                $this->runDemoArchiveStep($expectedSha256, $workDir, $case[0], $case[1]);

                $this->assertEquals('', $this->pmssReadFileOrEmpty($commandLog));
            });
        }
    }

    public function testRunPinnedRemoteArchiveStepRejectsUnsafePostExtractCommandsBeforeDownload(): void
    {
        $cases = [
            [''],
            ["make\ninstall"],
            ['make; install'],
            ['make && install'],
            ['make || true'],
            ["make\0install"],
            [123],
        ];

        foreach ($cases as $commands) {
            $this->withFakeDownloadBody('payload', function ($root, $commandLog, $dpkgCapture, $body, $expectedSha256) use ($commands): void {
                $this->runDemoArchiveStep($expectedSha256, $root.'/compile', 'archive.tar.gz', 'source', $commands);

                $this->assertEquals('', $this->pmssReadFileOrEmpty($commandLog));
            });
        }
    }

    public function testRunPinnedRemoteArchiveStepRejectsSymlinkedWorkspaceBeforeDownload(): void
    {
        $this->withFakeDownloadBody('payload', function ($root, $commandLog, $dpkgCapture, $body, $expectedSha256): void {
            $target = $root.'/real-workspace';
            $link = $root.'/linked-workspace';
            @mkdir($target, 0755, true);
            $this->pmssCreateSymlinkOrSkip($target, $link);

            $this->runDemoArchiveStep($expectedSha256, $link);

            $this->assertEquals('', $this->pmssReadFileOrEmpty($commandLog));
        });
    }

    public function testRunPinnedRemoteArchiveStepReturnsTrueForSharedExtraction(): void
    {
        $root = $this->pmssMakeTempDir('pmss-remote-archive-', 0700);
        $archiveRoot = $root.'/archive-root';
        $this->pmssWriteFile($archiveRoot.'/source/payload.txt', 'archive-ok');
        $archivePath = $root.'/archive.tar.gz';
        $this->pmssCreateTarGzArchive($archivePath, $archiveRoot, ['source'], '', '2>&1');

        $this->withFakeDownloadBody('', function ($root, $commandLog, $dpkgCapture, $body, $expectedSha256): void {
            $result = $this->runDemoArchiveStep($expectedSha256, $root.'/compile');

            $this->assertTrue($result, 'Expected successful archive extraction to report success');
            $this->assertEquals('archive-ok', (string) @file_get_contents($root.'/compile/source/payload.txt'));
            $this->assertStringContainsString('wget ', $this->pmssReadFileOrEmpty($commandLog));
        }, ['PMSS_TEST_WGET_FILE' => $archivePath]);
    }

    public function testRunPinnedRemoteArchiveStepExtractsWithoutArchiveOwnerOrModes(): void
    {
        $root = $this->pmssMakeTempDir('pmss-remote-archive-', 0700);
        $archiveRoot = $root.'/archive-root';
        $this->pmssWriteFile($archiveRoot.'/source/payload.txt', 'archive-ok');
        $archivePath = $root.'/archive.tar.gz';
        $this->pmssCreateTarGzArchive($archivePath, $archiveRoot, ['source'], '', '2>&1');

        $this->withFakeDownloadBody('', function ($root, $commandLog, $dpkgCapture, $body, $expectedSha256): void {
            // A recording tar in front of the real one: root extraction must never keep archive uids or modes.
            $this->pmssWriteExecutableFiles($root.'/bin', ['tar' => "#!/bin/sh\nprintf 'tar %s\\n' \"\$*\" >> \"\${PMSS_TEST_COMMAND_LOG}\"\nexec /bin/tar \"\$@\"\n"]);

            $this->assertTrue($this->runDemoArchiveStep($expectedSha256, $root.'/compile'));

            $tarLine = '';
            foreach (explode("\n", $this->pmssReadFileOrEmpty($commandLog)) as $line) {
                if (strpos($line, 'tar ') === 0) $tarLine = $line;
            }
            $this->assertStringContainsAllStrings(['--no-same-owner --no-same-permissions -xzf archive.tar.gz'], $tarLine);
            $this->assertEquals('archive-ok', (string) @file_get_contents($root.'/compile/source/payload.txt'));
        }, ['PMSS_TEST_WGET_FILE' => $archivePath]);
    }

    public function testInstallPinnedRemoteBinarySkipsDownloadWhenChecksumAlreadyMatches(): void
    {
        $this->withFakeDownloadBody('new-payload', function ($root, $commandLog, $dpkgCapture, $body, $expectedSha256): void {
            $destination = $this->pmssWriteRelativeFile($root, 'binary', $body);

            \pmssInstallPinnedRemoteBinary('demo binary', 'https://example.invalid/binary', $expectedSha256, $destination, true);

            $this->assertEquals($body, (string) file_get_contents($destination));
            $this->assertEquals('', $this->pmssReadFileOrEmpty($commandLog));
        });
    }

    public function testInstallPinnedRemoteBinaryWritesSafeMissingDestination(): void
    {
        $this->withFakeDownloadBody('payload', function ($root, $commandLog, $dpkgCapture, $body, $expectedSha256): void {
            $destination = $root.'/safe-binary';

            \pmssInstallPinnedRemoteBinary('demo binary', 'https://example.invalid/binary', $expectedSha256, $destination, true);

            $this->assertEquals($body, (string) file_get_contents($destination));
            $this->assertStringContainsString('install ', $this->pmssReadFileOrEmpty($commandLog));
        });
    }

    public function testInstallPinnedRemoteBinaryLogsFailedInstallCommand(): void
    {
        $this->withFakeDownloadBody('payload', function ($root, $commandLog, $dpkgCapture, $body, $expectedSha256): void {
            $destination = $root.'/safe-binary';

            [, $stdout] = $this->pmssCaptureStdout(function () use ($expectedSha256, $destination): void {
                \pmssInstallPinnedRemoteBinary('demo binary', 'https://example.invalid/binary', $expectedSha256, $destination, true);
            });

            $this->assertTrue(!is_file($destination), 'Failed install should not create the destination');
            $this->assertStringContainsString('install command failed with rc=42', $stdout);
            $this->assertStringContainsString('install ', $this->pmssReadFileOrEmpty($commandLog));
        }, ['PMSS_TEST_INSTALL_MODE' => 'fail']);
    }

    public function testInstallPinnedRemoteBinaryLogsPostInstallChecksumMismatch(): void
    {
        $this->withFakeDownloadBody('payload', function ($root, $commandLog, $dpkgCapture, $body, $expectedSha256): void {
            $destination = $root.'/safe-binary';

            [, $stdout] = $this->pmssCaptureStdout(function () use ($expectedSha256, $destination): void {
                \pmssInstallPinnedRemoteBinary('demo binary', 'https://example.invalid/binary', $expectedSha256, $destination, true);
            });

            $this->assertEquals('corrupt', (string) file_get_contents($destination));
            $this->assertStringContainsString('installed checksum mismatch', $stdout);
            $this->assertStringContainsString('install ', $this->pmssReadFileOrEmpty($commandLog));
        }, ['PMSS_TEST_INSTALL_MODE' => 'corrupt']);
    }

    public function testInstallPinnedRemoteBinaryRejectsUnsafeDestinationsBeforeDownload(): void
    {
        $this->withFakeDownloadBody('payload', function ($root, $commandLog, $dpkgCapture, $body, $expectedSha256): void {
            $realDestination = $this->pmssWriteRelativeFile($root, 'real-binary', 'original');
            $linkDestination = $root.'/link-binary';
            $this->pmssCreateSymlinkOrSkip($realDestination, $linkDestination);

            foreach ([$root.'/missing-parent/binary', $root.'/safe/../binary', $linkDestination] as $destination) {
                \pmssInstallPinnedRemoteBinary('demo binary', 'https://example.invalid/binary', $expectedSha256, $destination, true);
            }

            $this->assertEquals('', $this->pmssReadFileOrEmpty($commandLog));
            $this->assertEquals('original', (string) file_get_contents($realDestination));
        });
    }

    public function testInstallPinnedRemoteDebPackageInvokesDpkgForMatchingPackage(): void
    {
        $this->pmssAssertNoNewGlobMatches(sys_get_temp_dir().'/pmss-remote-deb-*', function (): void {
            $this->withFakeDownloadBody('package-payload', function ($root, $commandLog, $dpkgCapture, $body, $expectedSha256): void {
                $result = \pmssInstallPinnedRemoteDebPackage('demo package', 'https://example.invalid/demo.deb', $expectedSha256);

                $this->assertTrue($result, 'Expected matching package install to succeed');
                $this->assertEquals($body, (string) file_get_contents($dpkgCapture));
                $this->assertStringContainsAllStrings(['wget ', 'dpkg '], $this->pmssReadFileOrEmpty($commandLog));
            });
        }, 'Successful package install should clean temp files');
    }

    public function testInstallPinnedRemoteDebPackageReturnsDryRunSuccessWithoutCommands(): void
    {
        $this->pmssAssertNoNewGlobMatches(sys_get_temp_dir().'/pmss-remote-deb-*', function (): void {
            $this->withFakeDownloadBody('package-payload', function ($root, $commandLog, $dpkgCapture, $body, $expectedSha256): void {
                $result = \pmssInstallPinnedRemoteDebPackage('demo package', 'https://example.invalid/demo.deb', $expectedSha256);

                $this->assertTrue($result, 'Expected dry-run package install to report success');
                $this->assertEquals('', $this->pmssReadFileOrEmpty($commandLog));
                $this->assertTrue(!is_file($dpkgCapture), 'Dry-run should not invoke dpkg');
            }, ['PMSS_DRY_RUN' => '1']);
        }, 'Dry-run package install should clean temp files');
    }
}
