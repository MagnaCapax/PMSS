<?php
namespace PMSS\Tests;

// Tests for runtime helpers (loaded via scripts/lib/update.php)
require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../common/updateBootstrapShim.php';
require_once dirname(__DIR__, 2).'/log.php';

class RuntimeTest extends TestCase
{
    public function testRegularReadPayloadAndMetadataCharacterization(): void
    {
        $path = $this->pmssMakeTempFile('pmss-read-contract-');
        // A read itself moves atime (relatime sets it to the read's own second on the first read after a write), so the
        // snapshot taken before the reads can only match the opened inode's snapshot without it.
        $withoutAtime = static function (?array $stat): ?array {
            return $stat === null ? null : array_diff_key($stat, ['atime' => true, 8 => true]);
        };
        foreach (['', '0', " a\r\nb\n", "binary\0bytes", str_repeat('x', 4097)] as $bytes) {
            $this->pmssWriteFile($path, $bytes);
            clearstatcache(true, $path);
            $before = lstat($path);
            $this->assertSame($bytes, \pmssReadRegularFileContents($path));
            foreach ([1, max(1, strlen($bytes)), max(1, strlen($bytes) + 1)] as $limit) {
                $metadata = ['stale' => true];
                $accepted = strlen($bytes) <= $limit;
                $this->assertSame($accepted ? $bytes : null,
                    \pmssReadRegularFileContentsVerified($path, $before['uid'], $limit, $metadata));
                $this->assertSame($accepted ? $withoutAtime($before) : null, $withoutAtime($metadata));
            }
            $metadata = ['stale' => true];
            $this->assertSame(null, \pmssReadRegularFileContentsVerified($path, $before['uid'] + 1, 8192, $metadata));
            $this->assertSame(null, $metadata);
        }
    }

    public function testRegularReadPathAndLimitCharacterization(): void
    {
        $root = $this->pmssMakeTempDir('pmss-read-path-contract-');
        $path = $this->pmssWriteFile($root.'/record', 'kept');
        symlink($path, $root.'/symlink');
        link($path, $root.'/hardlink');
        foreach (['', "bad\0path", $root, $root.'/missing', $root.'/symlink', $root.'/hardlink', $path] as $invalid) {
            $metadata = ['stale' => true];
            $this->assertSame(null, \pmssReadRegularFileContents($invalid));
            $this->assertSame(null, \pmssReadRegularFileContentsVerified($invalid, null, 4096, $metadata));
            $this->assertSame(null, $metadata);
        }
        // Removing the extra link restores the valid single-link file contract.
        unlink($root.'/hardlink');
        foreach ([PHP_INT_MIN, -1, 0, PHP_INT_MAX] as $invalidLimit) {
            $metadata = ['stale' => true];
            $this->assertSame(null, \pmssReadRegularFileContentsVerified($path, null, $invalidLimit, $metadata));
            $this->assertSame(null, $metadata);
        }
        $previous = getcwd();
        try {
            chdir($root);
            $this->assertSame('kept', \pmssReadRegularFileContents('record'));
            $this->assertSame(null, \pmssReadRegularFileContentsVerified('record'));
        } finally {
            chdir($previous);
        }
    }

    public function testFilesystemFacadeAloneExportsAllResponsibilityGroups(): void
    {
        $script = 'require_once '.var_export(dirname(__DIR__, 2).'/runtime/filesystem.php', true).';';
        $symbols = ['pmssDirectoryEntriesRead', 'pmssCreatePrivateTempFile', 'pmssStreamWriteAll', 'pmssRegularFileOpenVerified', 'pmssSerializedArrayDecode',
            'pmssReadRegularFileContentsVerified', 'pmssReadSerializedArrayFile', 'pmssColonRecordFieldsLookup',
            'pmssProcMeminfoFieldsRead', 'pmssHostnameIsValid', 'pmssNetworkPortParseDigits'];
        $script .= 'echo json_encode(array_map("function_exists", '.var_export($symbols, true).'));';
        $this->assertSame(array_fill(0, count($symbols), true), $this->pmssRunInlinePhpJson($script));
    }

    public function testRegularReadOpenedInodeAndCleanupCharacterization(): void
    {
        // Only the child's filesystem calls are injected; the fixture stream is real.
        $script = 'namespace RegularReadFixture; require_once '.var_export(dirname(__DIR__, 2).'/testing/filesystem.php', true).';'.<<<'PHP'
function fopen($path, $mode) { return $GLOBALS['mode'] === 'open' ? false : \fopen($path, $mode); }
function fstat($handle) {
    if ($GLOBALS['mode'] === 'stat') return false;
    $stat = \fstat($handle);
    foreach (['dev', 'ino', 'uid', 'size'] as $field) {
        if ($GLOBALS['mode'] === $field) ++$stat[$field];
    }
    if ($GLOBALS['mode'] === 'type') $stat['mode'] = 0010600;
    if ($GLOBALS['mode'] === 'links') $stat['nlink'] = 2;
    return $stat;
}
function stream_get_contents($handle, $length = -1) {
    ++$GLOBALS['reads'];
    if ($GLOBALS['mode'] === 'throw') throw $GLOBALS['failure'];
    return ['read' => false, 'short' => 'ke', 'long' => 'keptmore'][$GLOBALS['mode']]
        ?? \stream_get_contents($handle, $length);
}
function fclose($handle) { ++$GLOBALS['closes']; return \fclose($handle); }
PHP;
        // The same behavior matrix runs before and after module decomposition.
        $modules = [];
        foreach (['filesystemStream.php', 'filesystemRead.php'] as $module) {
            if (is_file(dirname(__DIR__, 2).'/runtime/'.$module)) $modules[] = $module;
        }
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/filesystem.php', 'RegularReadFixture', $modules);
        $script .= <<<'PHP'
[$GLOBALS['mode'], $bounded] = json_decode(getenv('PMSS_TEST_REGULAR_READ'), true);
$GLOBALS['reads'] = $GLOBALS['closes'] = 0;
$GLOBALS['failure'] = new \RuntimeException('read failure');
$path = getenv('PMSS_TEST_REGULAR_PATH');
$metadata = ['stale' => true];
[$value, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\'.($bounded
    ? 'pmssReadRegularFileContentsVerified' : 'pmssReadRegularFileContents'),
    $bounded ? [$path, \fileowner($path), 4, &$metadata] : [$path]);
echo json_encode([$value, $GLOBALS['reads'], $GLOBALS['closes'], $caught === $GLOBALS['failure'],
    $bounded ? ($metadata === null ? null : $metadata === \stat($path)) : 'unused']);
PHP;
        $path = $this->pmssWriteFile($this->pmssMakeTempFile('pmss-opened-read-contract-'), 'kept');
        foreach (['normal', 'open', 'stat', 'dev', 'ino', 'type', 'links', 'uid', 'size', 'read', 'short', 'long', 'throw'] as $mode) {
            foreach ([false, true] as $bounded) {
                $blocked = in_array($mode, ['open', 'stat', 'dev', 'ino', 'type', 'links'], true)
                    || ($bounded && in_array($mode, ['uid', 'size'], true));
                $value = $blocked || in_array($mode, ['read', 'throw'], true) ? null
                    : (['short' => 'ke', 'long' => 'keptmore'][$mode] ?? 'kept');
                if ($bounded && $mode !== 'normal') $value = null;
                $this->assertSame([$value, $blocked ? 0 : 1, $mode === 'open' ? 0 : 1, $mode === 'throw',
                    $bounded ? ($value === null ? null : true) : 'unused'], $this->pmssRunInlinePhpJson($script, [
                        'PMSS_TEST_REGULAR_READ' => json_encode([$mode, $bounded]), 'PMSS_TEST_REGULAR_PATH' => $path,
                    ]), $mode.($bounded ? ' bounded' : ' unbounded'));
            }
        }
    }

    public function testRegularReadDerivedFormatsCharacterization(): void
    {
        $path = $this->pmssMakeTempFile('pmss-read-format-contract-');
        foreach ([['', '', [], null, 99], [" 0012\r\n", '0012', [' 0012'], '0012', 12],
            ["one\n\n  two \r\n", "one\n\n  two", ['one', '  two '], null, 99],
            ['-1', '-1', ['-1'], null, 99], ['0', '0', ['0'], '0', 0]] as $case) {
            $this->pmssWriteFile($path, $case[0]);
            $this->assertSame($case[1], \pmssReadRegularFileTrimmed($path));
            $this->assertSame($case[2], \pmssReadRegularFileNonEmptyLines($path));
            $this->assertSame($case[3], \pmssReadRegularFileDigits($path));
            $this->assertSame($case[4], \pmssReadRegularFileInt($path, 99));
        }
        foreach ([[], ['zero' => 0, 'false' => false, 'nested' => ['binary' => "a\0b"]], 'text', 0, null, false, 1.5, (object) ['field' => 'value']] as $value) {
            $raw = serialize($value);
            $this->assertSame(is_array($value) ? $value : null, \pmssSerializedArrayDecode($raw));
            $this->pmssWriteFile($path, $raw);
            $this->assertSame(is_array($value) ? $value : null, \pmssReadSerializedArrayFile($path));
        }
    }

    public function testSerializedArrayDecodePreservesLegacyPayloadRules(): void
    {
        foreach (['', 'invalid', 'a:1:{', 'a:1:{i:0;s:4:"cut";}', "\0".serialize([])] as $raw) {
            $this->assertSame(null, \pmssSerializedArrayDecode($raw));
        }
        // Keep PHP's accepted trailing bytes and nested object placeholders unchanged.
        $this->assertSame(['value' => null], \pmssSerializedArrayDecode(serialize(['value' => null])."\n"));
        $decoded = \pmssSerializedArrayDecode(serialize(['object' => (object) ['field' => 'value']]));
        $this->assertSame('__PHP_Incomplete_Class', get_class($decoded['object']));
        $this->assertSame(['__PHP_Incomplete_Class_Name' => 'stdClass', 'field' => 'value'], (array) $decoded['object']);
    }

    public function testNumericFileReadersRejectNulWithoutChangingRawReads(): void
    {
        $path = $this->pmssMakeTempFile('pmss-numeric-bytes-');
        foreach ([
            'leading NUL' => ["\0".'123', null, 99],
            'trailing NUL' => ["123\0", null, 99],
            'embedded NUL' => ["12\0".'3', null, 99],
            'wrapped NUL' => ["\0 00123\r\n\0", null, 99],
            'NUL after whitespace' => [" \t\0".'123', null, 99],
            'NUL before whitespace' => ["123\0\r\n", null, 99],
            'NUL around zero' => ["\0".'0'."\0", null, 99],
            'only NUL' => ["\0", null, 99],
            'legacy whitespace' => [" \t\r\n\x0B".'00123'."\x0B\r\n\t ", '00123', 123],
            'zero' => [" 0000\n", '0000', 0],
            'maximum' => ["\t".PHP_INT_MAX."\n", (string) PHP_INT_MAX, PHP_INT_MAX],
            'oversized digits' => [(string) PHP_INT_MAX.'0', (string) PHP_INT_MAX.'0', 99],
            'empty' => ['', null, 99],
            'whitespace only' => [" \t\r\n\x0B", null, 99],
            'signed' => ['+123', null, 99],
            'fractional' => ['12.3', null, 99],
        ] as $label => [$raw, $digits, $integer]) {
            $this->assertSame(strlen($raw), file_put_contents($path, $raw));
            $this->assertSame($digits, \pmssReadRegularFileDigits($path), $label);
            $this->assertSame($integer, \pmssReadRegularFileInt($path, 99), $label);
            // The binary and generic text readers retain their separate contracts.
            $this->assertSame($raw, \pmssReadRegularFileContents($path), $label);
            $this->assertSame(trim($raw), \pmssReadRegularFileTrimmed($path), $label);
        }
    }

    public function testCompleteWriteRejectsNulPathBeforeWriter(): void
    {
        $calls = 0;
        $writer = static function (string $path, string $content) use (&$calls): int {
            $calls++;
            return strlen($content);
        };
        $this->assertFalse(\pmssFileWriteComplete("bad\0path", 'payload', 0, $writer));
        $this->assertFalse(\pmssFileWriteComplete("bad\0path", 'payload'));
        $this->assertSame(0, $calls);
        $this->assertTrue(\pmssFileWriteComplete('/unused-valid-path', 'payload', 0, $writer));
        $this->assertSame(1, $calls);
    }

    public function testVerifiedReadRejectsOverflowingLimit(): void
    {
        $path = $this->pmssMakeTempFile('pmss-read-limit-');
        $this->assertSame(1, file_put_contents($path, 'x'));
        $metadata = ['stale' => true];
        $this->assertSame(null, \pmssReadRegularFileContentsVerified($path, null, PHP_INT_MAX, $metadata));
        $this->assertSame(null, $metadata);
        $this->assertSame('x', \pmssReadRegularFileContentsVerified($path, null, 1));
    }

    public function testRegularReadersRejectLinkAndFifoWithoutBlocking(): void
    {
        if (!function_exists('posix_mkfifo') || trim($this->pmssRunShellCommand('command -v timeout', [], '')) === '') {
            throw new SkipTest('FIFO or timeout unavailable');
        }
        $dir = $this->pmssMakeTempDir('pmss-read-fifo-');
        $target = $this->pmssWriteFile($dir.'/target', 'kept');
        chmod($target, 0640);
        $before = lstat($target);
        $this->assertTrue(symlink($target, $dir.'/linked'));
        $this->assertTrue(posix_mkfifo($dir.'/fifo', 0600));
        $code = 'require '.var_export(dirname(__DIR__, 2).'/runtime.php', true).'; '
            .'echo json_encode([pmssReadRegularFileContents('.var_export($dir.'/linked', true).'),'
            .'pmssReadRegularFileContents('.var_export($dir.'/fifo', true).'),'
            .'pmssReadRegularFileContentsVerified('.var_export($dir.'/fifo', true).')]);';
        $result = $this->pmssExecShellCommand('timeout --kill-after=2s 5s '.$this->pmssBuildInlinePhpCommand($code), [], '');
        $this->pmssAssertArraySubsetSame(['rc' => 0, 'output' => '[null,null,null]'], $result);
        $this->pmssAssertPathOwnerAndModeSame($before, $target);
        $this->assertSame('kept', file_get_contents($target));
    }

    public function testCliDiagnosticReturnPreservesBytesAndContinues(): void
    {
        foreach (['', "failure\n", "  failure  ", "first\nsecond\n", "binary\0payload"] as $message) {
            $code = 'require '.var_export(dirname(__DIR__, 2).'/runtime/cli.php', true).'; '
                .'echo pmssCliReturnWithStderr('.var_export($message, true).', 7); echo " continued";';
            $capture = $this->pmssExecInlinePhpWithTempStderr($code);
            $this->pmssAssertArraySubsetSame(['rc' => 0, 'output' => '7 continued'], $capture['result']);
            $this->assertSame($message, file_get_contents($capture['stderrPath']));
        }
    }

    public function testCliDiagnosticExitPreservesBytesAndStatus(): void
    {
        foreach ([0, 1, 2, 7, 255] as $exitCode) {
            foreach (['', "failure\n", "  failure  ", "first\nsecond\n", "binary\0payload"] as $message) {
                $code = 'require '.var_export(dirname(__DIR__, 2).'/runtime/cli.php', true).'; '
                    .'exit(pmssCliReturnWithStderr('.var_export($message, true).', '.$exitCode.')); echo "unexpected return";';
                $capture = $this->pmssExecInlinePhpWithTempStderr($code);
                $this->pmssAssertArraySubsetSame(['rc' => $exitCode, 'output' => ''], $capture['result']);
                $this->assertSame($message, file_get_contents($capture['stderrPath']));
            }
        }
    }

    /** A library that requires runtime/environment.php directly must not leave pmssLogDir() without its default. */
    public function testDirectEnvironmentRequireBeforeUpdateLoggingKeepsLogDirDefault(): void
    {
        $lib = dirname(__DIR__, 2);
        foreach (['rtorrentPortReservations.php', 'userTransfer/qbittorrentLegacyCategories.php',
            'nginxConfig/userConfigsReconcile.php', 'lighttpd/dockerClientProxy.php'] as $consumer) {
            $script = 'require_once '.var_export($lib.'/'.$consumer, true).'; '
                .'require_once '.var_export($lib.'/update/logging.php', true).'; '
                .'echo json_encode([PMSS_LOG_FILE, pmssRuntimeDir(), pmssStateDir()]);';
            $this->assertSame(['/var/log/pmss/update.log', '/var/run/pmss', '/var/lib/pmss'],
                $this->pmssRunInlinePhpJson($script, ['PMSS_LOG_DIR' => '', 'PMSS_RUNTIME_DIR' => '', 'PMSS_STATE_DIR' => '']), $consumer);
        }
    }

    public function testRuntimeRequireOnceOwnsDefinitionContract(): void
    {
        $runtime = var_export(dirname(__DIR__, 3).'/lib/runtime.php', true);
        $script = "require_once {$runtime}; require_once {$runtime}; echo json_encode([".
            "'runCommand'=>function_exists('runCommand'),".
            "'capture'=>function_exists('pmssCommandCapture'),".
            "'build'=>function_exists('pmssBuildCommand'),".
            "'snapshot'=>function_exists('pmssRunSnapshotLogTask')".
            "]);";

        $this->assertSame([
            'runCommand' => true,
            'capture'    => true,
            'build'      => true,
            'snapshot'   => true,
        ], $this->pmssRunInlinePhpJson($script));
    }

    public function testRuntimeFacadeExportsDecomposedHelperSurface(): void
    {
        $runtime = var_export(dirname(__DIR__, 3).'/lib/runtime.php', true);
        $script = "require_once {$runtime}; echo json_encode([".
            "'time_keys'=>array_keys(pmssStatsCompareTimesBuild(0)),".
            "'size_bytes'=>(int) pmssParseSizeToBytes('1G', true, true),".
            "'argv_quote'=>pmssCommandArgvShellQuote(['alpha beta', 'gamma']),".
            "'build_command'=>pmssBuildCommand('printf', ['alpha beta', 'gamma']),".
            "'config_columns'=>pmssConfigLineColumns('alpha beta', 2),".
            "'port'=>pmssNetworkPortParseDigits('8443', 1024, 65535),".
            "'lock'=>basename(pmssRuntimeLockPath('pmss-runtime-facade.lock')),".
            "'tty_default'=>pmssStreamIsTty(null, true),".
            "'systemd_action'=>pmssSystemdUnitActionNameIsSafe('restart'),".
            "'hostname'=>pmssHostnameIsValid('example.com'),".
            "'capture'=>function_exists('pmssCommandCapture')".
            "]);";

        $this->assertSame([
            'time_keys'      => ['month', 'week', 'day', 'hour', '15min'],
            'size_bytes'     => 1073741824,
            'argv_quote'     => "'alpha beta' 'gamma'",
            'build_command'  => "printf 'alpha beta' 'gamma'",
            'config_columns' => ['alpha', 'beta'],
            'port'           => 8443,
            'lock'           => 'pmss-runtime-facade.lock',
            'tty_default'    => true,
            'systemd_action' => true,
            'hostname'       => true,
            'capture'        => true,
        ], $this->pmssRunInlinePhpJson($script));
    }

    public function testFiniteFloatRejectsMalformedAndOverflowedValues(): void
    {
        foreach ([null, false, true, [], new \stdClass(), '', 'invalid', "\0 12.5 \0", 'INF', 'NAN', INF, -INF, NAN, '1e999', '-1e999'] as $value) {
            $this->assertSame(null, \pmssFiniteFloat($value));
            $this->assertSame(null, \pmssFiniteNonNegativeFloat($value));
        }
    }

    public function testFiniteFloatPreservesNumericValuesAndCallerRangePolicy(): void
    {
        foreach ([[0, 0.0], [-0.0, -0.0], [42, 42.0], [12.5, 12.5], ['12.5', 12.5],
            ['1e3', 1000.0], ['1e-999', 0.0], [-2, -2.0], ['-2.5', -2.5],
            [PHP_INT_MAX, (float) PHP_INT_MAX], [PHP_FLOAT_MAX, PHP_FLOAT_MAX]] as [$value, $expected]) {
            $this->assertSame($expected, \pmssFiniteFloat($value));
            $this->assertSame($expected >= 0 ? $expected : null, \pmssFiniteNonNegativeFloat($value));
        }
        // Keep the running PHP version's numeric-string whitespace rules, including PHP 7.3.
        foreach ([' 12.5', '12.5 ', "12.5\n"] as $value) {
            $this->assertSame(is_numeric($value) ? (float) $value : null, \pmssFiniteFloat($value));
        }
    }

    public function testCreatePrivateTempDirKeepsPrivateScopeAndMode(): void
    {
        $path = \pmssCreatePrivateTempDir('pmss-runtime-private-');
        $this->assertTrue(is_string($path) && is_dir($path), 'Expected private temp directory');

        try {
            $this->assertSame($path, \pmssPrivateTempDirRealpath($path, 'pmss-runtime-private-'));
            $this->assertSame('0700', sprintf('%04o', fileperms($path) & 0777));
        } finally {
            if (is_string($path) && is_dir($path)) {
                @rmdir($path);
            }
        }
    }

    public function testCreatePrivateTempDirRestoresModeUnderRestrictiveUmask(): void
    {
        $priorUmask = umask(0777);
        $path = null;
        try {
            $path = \pmssCreatePrivateTempDir('pmss-runtime-umask-');
            $this->assertTrue(is_string($path) && is_dir($path));
            clearstatcache(true, (string) $path);
            $this->assertSame(0700, fileperms($path) & 0777);
        } finally {
            umask($priorUmask);
            if (is_string($path) && is_dir($path)) @rmdir($path);
        }
    }

    public function testPrivateTempBaseDirRejectsUnsafeBoundaryMatrix(): void
    {
        $file = $this->pmssMakeTempFile('pmss-temp-base-file-');
        foreach (['', '/', '/definitely-not-a-real-pmss-temp-dir', $file, "/tmp/pmss\0bad"] as $path) {
            $this->assertSame(null, \pmssPrivateTempBaseDirRealpath($path), 'Unexpected temp base result for '.var_export($path, true));
        }
    }

    public function testPrivateTempBaseDirAcceptsWritableDirectory(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-temp-base-ok-');
        $this->assertSame(realpath($dir), \pmssPrivateTempBaseDirRealpath($dir));
    }

    public function testCreatePrivateTempFileKeepsPrivateScope(): void
    {
        $prefix = 'pmss-runtime-file-';
        $path = \pmssCreatePrivateTempFile($prefix);
        $base = \pmssPrivateTempBaseDirRealpath();
        $this->assertTrue(is_string($path) && is_file($path), 'Expected private temp file');

        try {
            $real = realpath((string) $path);
            $this->assertTrue(is_string($base), 'Expected usable system temp base');
            $this->assertTrue(is_string($real) && strpos($real, $base.DIRECTORY_SEPARATOR) === 0, 'Temp file escaped system temp base');
            $this->assertTrue(strpos(basename((string) $real), $prefix) === 0, 'Temp file prefix mismatch');
        } finally {
            if (is_string($path) && is_file($path) && !is_link($path)) {
                @unlink($path);
            }
        }
    }

    public function testCreatePrivateTempFileRejectsUnsafePrefix(): void
    {
        $this->assertSame(null, \pmssCreatePrivateTempFile('../pmss-runtime-private'));
    }

    public function testCreatePrivateTempDirRejectsUnsafePrefix(): void
    {
        [$result] = $this->pmssCaptureStdout(static function () {
            return \pmssCreatePrivateTempDir('../pmss-runtime-private');
        });
        $this->assertSame(null, $result);
    }

    public function testRuntimeKeepsCliGuardStubCompatibility(): void
    {
        $runtime = var_export(dirname(__DIR__, 3).'/lib/runtime.php', true);
        $script = "function pmssRequireCli(string \$message = '', ?int \$failureCode = 1): bool { return false; } ".
            "require_once {$runtime}; echo json_encode([".
            "'cli'=>pmssRequireCli(),".
            "'entrypoint'=>function_exists('pmssPrepareCliEntrypoint')".
            "]);";

        $this->assertSame([
            'cli'        => false,
            'entrypoint' => true,
        ], $this->pmssRunInlinePhpJson($script));
    }

    public function testPmssPrepareCliEntrypointAppendsArgumentsToGlobalArgv(): void
    {
        $this->withRuntimeArgv(['wrapper.php'], function (): void {
            \pmssPrepareCliEntrypoint(false, ['--quiet']);
            $this->assertEquals(['wrapper.php', '--quiet'], $GLOBALS['argv']);
            $this->assertEquals($GLOBALS['argv'], $_SERVER['argv']);
        });
    }

    public function testPmssRequireCliEntrypointScriptLoadsTargetWithAdjustedArgv(): void
    {
        $originalCapture = $GLOBALS['PMSS_RUNTIME_TEST_ENTRYPOINT'] ?? null;
        $tempDir = $this->pmssMakeTempDir('pmss-runtime-entrypoint-');
        $scriptPath = $tempDir.'/capture.php';
        $this->pmssWriteFile(
            $scriptPath,
            "<?php\n".
            "\$GLOBALS['PMSS_RUNTIME_TEST_ENTRYPOINT'] = [\n".
            "    'argv' => \$GLOBALS['argv'] ?? [],\n".
            "    'serverArgv' => \$_SERVER['argv'] ?? [],\n".
            "];\n"
        );

        try {
            $this->withRuntimeArgv(['wrapper.php'], function () use ($tempDir): void {
                \pmssRequireCliEntrypointScript($tempDir, 'capture.php', false, ['--json']);
                $capture = $GLOBALS['PMSS_RUNTIME_TEST_ENTRYPOINT'] ?? null;
                $this->assertTrue(is_array($capture), 'Expected delegated entrypoint capture');
                $this->assertEquals(['wrapper.php', '--json'], $capture['argv']);
                $this->assertEquals($capture['argv'], $capture['serverArgv']);
            });
        } finally {
            if ($originalCapture === null) {
                unset($GLOBALS['PMSS_RUNTIME_TEST_ENTRYPOINT']);
            } else {
                $GLOBALS['PMSS_RUNTIME_TEST_ENTRYPOINT'] = $originalCapture;
            }
        }
    }

    public function testPmssRequireCliEntrypointScriptRunsShebangTargetAsMainScript(): void
    {
        $runtime = var_export(dirname(__DIR__, 3).'/lib/runtime.php', true);
        $tempDir = $this->pmssMakeTempDir('pmss-runtime-entrypoint-shebang-');
        $baseDir = $tempDir.'/base';
        $targetPath = $baseDir.'/util/shebangTarget.php';
        $wrapperPath = $baseDir.'/wrapper.php';

        $this->pmssWriteExecutableFile(
            $targetPath,
            "#!/usr/bin/env php\n".
            "<?php\n".
            "declare(strict_types=1);\n".
            "require_once {$runtime};\n".
            "function pmssRuntimeTestShebangMain(array \$argv): int {\n".
            "    echo json_encode(['script' => basename((string) (\$_SERVER['SCRIPT_FILENAME'] ?? '')), 'argv' => array_map('basename', \$argv)]);\n".
            "    return 0;\n".
            "}\n".
            "pmssRunCliEntrypointWithArgv(__FILE__, 'pmssRuntimeTestShebangMain');\n"
        );
        $this->pmssWriteFile(
            $wrapperPath,
            "<?php\n".
            "require_once {$runtime};\n".
            "pmssRequireCliEntrypointScript(__DIR__, 'util/shebangTarget.php', false, ['--appended']);\n"
        );

        $result = $this->pmssExecArgvCommand([PHP_BINARY, $wrapperPath, '--json']);
        $this->assertSame(0, $result['rc'], $result['output']);
        $this->pmssAssertStringNotContainsString('#!/usr/bin/env php', $result['output']);
        $this->assertSame([
            'script' => 'shebangTarget.php',
            'argv' => ['shebangTarget.php', '--json', '--appended'],
        ], $this->pmssDecodeJsonArray($result['output']));
    }

    public function testCliEntrypointRelativePathSafetyMatrix(): void
    {
        foreach ([
            'capture.php' => true,
            'util/systemTest.php' => true,
            'util/nested-name_1.php' => true,
            '' => false,
            '/absolute.php' => false,
            '../outside.php' => false,
            'util/../outside.php' => false,
            'util//systemTest.php' => false,
            "util/bad\npath.php" => false,
            'util\\systemTest.php' => false,
        ] as $relativePath => $expected) {
            $this->assertSame($expected, \pmssCliEntrypointRelativePathIsSafe($relativePath), 'Unexpected CLI entrypoint path safety result for '.var_export($relativePath, true));
        }
    }

    public function testCliEntrypointScriptResolveReturnsCanonicalTarget(): void
    {
        $tempDir = $this->pmssMakeTempDir('pmss-runtime-entrypoint-resolve-');
        $baseDir = $tempDir.'/base';
        $scriptPath = $this->pmssWriteFile($baseDir.'/util/target.php', "<?php\n");

        $this->assertSame(realpath($scriptPath), \pmssCliEntrypointScriptResolve($baseDir, 'util/target.php'));
    }

    public function testCliEntrypointScriptResolveRejectsSymlinkEscape(): void
    {
        $tempDir = $this->pmssMakeTempDir('pmss-runtime-entrypoint-symlink-');
        $baseDir = $tempDir.'/base';
        $outsidePath = $this->pmssWriteFile($tempDir.'/outside.php', "<?php\n");
        @mkdir($baseDir.'/util', 0755, true);
        $this->pmssCreateSymlinkOrSkip($outsidePath, $baseDir.'/util/escaped.php');

        $this->assertThrowsRuntime(static function () use ($baseDir): void {
            \pmssCliEntrypointScriptResolve($baseDir, 'util/escaped.php');
        }, 'Unsafe CLI entrypoint script path');
    }

    public function testRequireCliEntrypointScriptRejectsTraversalBeforeRequire(): void
    {
        $tempDir = $this->pmssMakeTempDir('pmss-runtime-entrypoint-safe-');
        $baseDir = $tempDir.'/base';
        $outsidePath = $tempDir.'/outside.php';
        @mkdir($baseDir, 0755, true);
        $this->pmssWriteFile(
            $outsidePath,
            "<?php\n\$GLOBALS['PMSS_RUNTIME_TEST_OUTSIDE_REQUIRE'] = true;\n"
        );
        unset($GLOBALS['PMSS_RUNTIME_TEST_OUTSIDE_REQUIRE']);

        $this->assertThrowsRuntime(static function () use ($baseDir): void {
            \pmssRequireCliEntrypointScript($baseDir, '../outside.php');
        }, 'Unsafe CLI entrypoint relative path');
        $this->assertFalse(isset($GLOBALS['PMSS_RUNTIME_TEST_OUTSIDE_REQUIRE']), 'Unsafe relative path must not be required');
    }

    public function testDefaultCommandTimeoutIs1200Seconds(): void
    {
        $this->assertTrue(defined('PMSS_COMMAND_TIMEOUT_DEFAULT'));
        $this->assertEquals(1200, constant('PMSS_COMMAND_TIMEOUT_DEFAULT'));
    }

    public function testRunCommandEchoSuccessCapturesStdout(): void
    {
        $captured = [];
        $rc = \runCommand('echo HELLO_RUNTIME', false, $this->pmssMakeArrayLogger($captured));
        $this->assertEquals(0, $rc);
        $this->assertStringContainsString('HELLO_RUNTIME', $GLOBALS['PMSS_LAST_COMMAND_OUTPUT']['stdout'] ?? '');
    }

    public function testRunCommandRunsCompoundCommandsWithPathSet(): void
    {
        $this->assertTrue(getenv('PATH') !== false && getenv('PATH') !== '');
        $rc = \runCommand('if [ -n "x" ]; then printf COMPOUND_OK; fi', false, function (string $m): void {});
        $this->assertEquals(0, $rc);
        $this->assertSame('COMPOUND_OK', trim($GLOBALS['PMSS_LAST_COMMAND_OUTPUT']['stdout'] ?? ''));
        $rc = \runCommand('for word in A B; do printf "$word"; done | tr -d "\n"', false, function (string $m): void {});
        $this->assertEquals(0, $rc);
        $this->assertSame('AB', trim($GLOBALS['PMSS_LAST_COMMAND_OUTPUT']['stdout'] ?? ''));
    }

    public function testRunCommandFailureCapturesStderrAndNonZero(): void
    {
        $rc = \runCommand('ls /definitely-not-a-real-path-xyz 2>/dev/null; exit 2', false, function (string $m): void {});
        $this->assertTrue($rc !== 0);
        $err = $GLOBALS['PMSS_LAST_COMMAND_OUTPUT']['stderr'] ?? '';
        $this->assertTrue(is_string($err));
    }

    public function testRunCommandFailureLogKeepsStderrExcerpt(): void
    {
        $logs = [];
        $rc = \runCommand(
            'php -r '.escapeshellarg('fwrite(STDERR, "RUNTIME_ERR_MARKER\n"); exit(3);'),
            false,
            $this->pmssMakeArrayLogger($logs)
        );

        $this->assertEquals(3, $rc);
        $this->assertTrue($this->pmssMessagesContain($logs, 'Command failed (rc=3)'));
        $this->assertTrue($this->pmssMessagesContain($logs, 'RUNTIME_ERR_MARKER'));
    }

    public function testCommandCaptureKeepsStdoutStderrAndRc(): void
    {
        $result = \pmssCommandCapture(
            'php -r '.escapeshellarg('fwrite(STDOUT, "CAPTURE_OUT\n"); fwrite(STDERR, "CAPTURE_ERR\n"); exit(7);')
        );

        $this->assertEquals(7, $result['rc']);
        $this->assertEquals("CAPTURE_OUT\n", $result['stdout']);
        $this->assertEquals("CAPTURE_ERR\n", $result['stderr']);
    }

    public function testCommandCaptureRejectsNulBeforeShellQuoting(): void
    {
        foreach ($this->commandNulInputs() as $command) {
            foreach ([false, true] as $loginShell) {
                $this->assertSame(
                    ['rc' => 23, 'stdout' => '', 'stderr' => 'unsafe proc_open command'],
                    \pmssCommandCapture($command, 0, $loginShell, 'custom launch error', 23)
                );
            }
        }
    }

    public function testPipedCaptureRejectsNulBeforeLaunchingCommandPrefix(): void
    {
        foreach ($this->commandNulInputs() as $command) {
            foreach ([0, 2] as $timeout) {
                $result = \pmssCommandPipedCapture($command, 'nul-input-test', $timeout, 0, false, 'custom launch error', 17, true);
                $this->pmssAssertArraySubsetSame(['rc' => 17, 'stdout' => '', 'stderr' => 'unsafe proc_open command',
                    'timed_out' => false, 'launch_failed' => true, 'pipe_failed' => false], $result);
            }
        }
    }

    public function testInheritedTtyCaptureRejectsNulBeforeLaunch(): void
    {
        foreach ($this->commandNulInputs() as $command) {
            $result = \pmssCommandInheritedTtyCapture($command, 'nul-input-test', 0);
            $this->pmssAssertArraySubsetSame(['rc' => 1, 'stdout' => '', 'stderr' => 'unsafe proc_open command',
                'timed_out' => false, 'launch_failed' => true, 'pipe_failed' => false], $result);
        }
    }

    public function testRunCommandRejectsNulBeforeLoggingCommandOrLaunching(): void
    {
        foreach ($this->commandNulInputs() as $command) {
            foreach ([[false, false], [true, false], [false, true], [true, true]] as $options) {
                $logs = [];
                $GLOBALS['PMSS_LAST_COMMAND_OUTPUT'] = ['stdout' => 'stale', 'stderr' => 'stale'];
                $logger = $this->pmssMakeArrayLogger($logs);
                [$rc, $stdout] = $this->pmssCaptureStdout(static function () use ($command, $options, $logger): int {
                    return \runCommand($command, $options[0], $logger, $options[1]);
                });
                $this->assertSame(1, $rc);
                $this->assertSame('', $stdout);
                $this->assertSame(['[WARN] unsafe proc_open command'], $logs);
                $this->assertSame(['stdout' => '', 'stderr' => 'unsafe proc_open command'], $GLOBALS['PMSS_LAST_COMMAND_OUTPUT']);
            }
        }
    }

    /** NUL command bytes are invalid; empty commands and binary output remain valid. */
    public function testCommandCapturePreservesValidBoundaryInputs(): void
    {
        foreach ([
            ['', 0, '', ''],
            [' ', 0, '', ''],
            [':', 0, '', ''],
            ['printf out; printf err >&2; exit 7', 7, 'out', 'err'],
            ['printf "\\0"; printf "\\0" >&2', 0, "\0", "\0"],
            ['exit 127', 127, '', ''],
        ] as [$command, $rc, $stdout, $stderr]) {
            $this->assertSame(['rc' => $rc, 'stdout' => $stdout, 'stderr' => $stderr], \pmssCommandCapture($command));
        }
    }

    public function testPipedCaptureKeepsStdoutStderrRcShape(): void
    {
        $bash = '/bin/bash -lc '.escapeshellarg('printf PIPE_OUT; printf PIPE_ERR >&2; exit 6');
        $result = \pmssCommandPipedCapture($bash, 'pipe-shape-test', 0);

        $this->assertEquals(6, $result['rc']);
        $this->assertEquals('PIPE_OUT', $result['stdout']);
        $this->assertEquals('PIPE_ERR', $result['stderr']);
        $this->assertFalse($result['timed_out']);
        $this->assertFalse($result['launch_failed']);
        $this->assertFalse($result['pipe_failed']);
    }

    public function testPipedCaptureKeepsTailBoundedOutputSnapshot(): void
    {
        $code = 'fwrite(STDOUT, "1234567890"); fwrite(STDERR, "abcdefghij");';
        $bash = '/bin/bash -lc '.escapeshellarg($this->pmssBuildInlinePhpCommand($code));
        $result = \pmssCommandPipedCapture($bash, 'pipe-tail-test', 0, 4);

        $this->assertSame(['rc' => 0, 'stdout' => '7890', 'stderr' => 'ghij', 'timed_out' => false, 'launch_failed' => false, 'pipe_failed' => false], $result);
    }

    public function testPipedCaptureHonorsCwdAndEnvironment(): void
    {
        $cwd = $this->pmssMakeTempDir('pmss-piped-cwd-');
        $code = 'echo basename(getcwd()).":".getenv("PMSS_PIPE_ENV");';
        $bash = '/bin/bash -lc '.escapeshellarg($this->pmssBuildInlinePhpCommand($code));
        $result = \pmssCommandPipedCapture($bash, 'pipe-env-test', 0, 0, false, 'proc_open failed', 1, false, 'stream_select failed', $cwd, ['PMSS_PIPE_ENV' => 'ok']);

        $this->pmssAssertArraySubsetSame(['rc' => 0, 'stdout' => basename($cwd).':ok', 'stderr' => ''], $result);
    }

    public function testPipedCaptureRejectsUnsafeCwdBeforeLaunch(): void
    {
        $filePath = $this->pmssMakeTempFile('pmss-piped-cwd-file-');
        $bash = '/bin/bash -lc '.escapeshellarg('printf SHOULD_NOT_RUN');

        foreach (['', $filePath, '/definitely-not-a-real-pmss-cwd', "/tmp/pmss\0bad"] as $cwd) {
            $result = \pmssCommandPipedCapture($bash, 'pipe-cwd-safety-test', 0, 0, false, 'proc_open failed', 17, false, 'stream_select failed', $cwd);

            $this->pmssAssertArraySubsetSame(['rc' => 17, 'stdout' => '', 'stderr' => 'unsafe proc_open cwd',
                'timed_out' => false, 'launch_failed' => true, 'pipe_failed' => false], $result, 'cwd '.str_replace("\0", '\\0', $cwd).': ');
        }
    }

    public function testPipedCaptureRejectsUnsafeEnvironmentBeforeLaunch(): void
    {
        $cwd = $this->pmssMakeTempDir('pmss-piped-env-');
        $bash = '/bin/bash -lc '.escapeshellarg('printf SHOULD_NOT_RUN');

        foreach ([
            ['' => 'empty-key'],
            ['BAD=KEY' => 'value'],
            ["BAD\nKEY" => 'value'],
            ["PMSS_PIPE_ENV\n" => 'value'],
            ["PMSS_PIPE_ENV\r\n" => 'value'],
            ["PMSS_PIPE_ENV\r" => 'value'],
            ["PMSS_PIPE_ENV\t" => 'value'],
            ["PMSS_PIPE_ENV\0" => 'value'],
            ['PMSS_PIPE_ENV' => "bad\0value"],
            ['PMSS_PIPE_ENV' => ['not' => 'scalar']],
        ] as $env) {
            $result = \pmssCommandPipedCapture($bash, 'pipe-env-safety-test', 0, 0, false, 'proc_open failed', 19, false, 'stream_select failed', $cwd, $env);

            $this->pmssAssertArraySubsetSame(['rc' => 19, 'stdout' => '', 'stderr' => 'unsafe proc_open environment',
                'timed_out' => false, 'launch_failed' => true, 'pipe_failed' => false], $result);
        }
    }

    public function testPipedCapturePreservesLiteralEnvironmentValues(): void
    {
        $env = [
            'pmss_test_env' => "\nline one\nline two\n",
            '_PMSS_EMPTY' => '',
            'PMSS_NUMBER' => 42,
            'PMSS_FLOAT' => 1.25,
            'PMSS_TRUE' => true,
            'PMSS_FALSE' => false,
        ];
        // Native process launch may omit empty entries; their effective string value stays empty.
        $code = 'echo json_encode(array_map(static function ($key) { return (string) getenv($key); }, '
            .var_export(array_keys($env), true).'));';
        $command = $this->pmssBuildInlinePhpCommand($code);
        $result = \pmssCommandPipedCapture($command, 'pipe-env-literal-test', 2, 0, false, 'proc_open failed', 1, false, 'stream_select failed', null, $env);

        // Direct process values stay literal; only variable names use the identifier grammar.
        $this->assertSame([
            'rc' => 0,
            'stdout' => json_encode(["\nline one\nline two\n", '', '42', '1.25', '1', '']),
            'stderr' => '',
            'timed_out' => false,
            'launch_failed' => false,
            'pipe_failed' => false,
        ], $result);
    }

    public function testInheritedStdioKeepsEveryByteOfARedirectedStdoutFile(): void
    {
        // The suite runner and cron jobs write stdout to a regular file. Inherited-stdio launches
        // must not move that file's offset: everything echoed or written by a child stays in order.
        $out = $this->pmssMakeTempFile('pmss-inherit-stdout-');
        $lib = dirname(__DIR__, 2);
        $code = 'require '.var_export($lib.'/runtime.php', true).'; '
            .'require_once '.var_export($lib.'/user/credentialProcess.php', true).'; '
            .'fwrite(STDOUT, "A-fwrite\n"); echo "B-echo\n"; passthru("echo C-child"); '
            .'pmssCommandInheritedTtyCapture("/bin/echo D-inherited", "inherit-order-test", 5); '
            .'fwrite(STDOUT, "E-fwrite\n"); echo "F-echo\n"; '
            .'pmssCredentialProcessRun("/bin/echo G-credential", null); '
            .'fwrite(STDOUT, "H-fwrite\n");';
        $result = $this->pmssExecShellCommand('timeout --kill-after=2s 10s '.$this->pmssBuildInlinePhpCommand($code)
            .' > '.escapeshellarg($out), [], '2>/dev/null');
        $this->assertSame(0, $result['rc']);
        $this->assertSame("A-fwrite\nB-echo\nC-child\nD-inherited\nE-fwrite\nF-echo\nG-credential\nH-fwrite\n",
            file_get_contents($out));
    }

    public function testInheritedTtyCaptureKeepsResultShape(): void
    {
        foreach ([0, 5, 42, 124, 137, 255] as $rc) {
            $result = \pmssCommandInheritedTtyCapture('/bin/bash -c '.escapeshellarg('exit '.$rc), 'tty-shape-test', 2);
            $this->assertSame(['rc' => $rc, 'stdout' => '', 'stderr' => '', 'timed_out' => false, 'launch_failed' => false, 'pipe_failed' => false], $result);
        }
    }

    /** Freeze independent channel tails, EOF handling, and ordinary timeout-shaped exit codes. */
    public function testCommandCaptureChannelCharacterization(): void
    {
        foreach ([0, 1, 4, 8192, 20000] as $limit) {
            $stdout = str_repeat('0123456789', 2000)."\0out\n";
            $stderr = str_repeat('abcdefghij', 2000)."\0err\n";
            $code = 'if (fread(STDIN, 1) !== "") exit(1); fwrite(STDOUT, '.var_export($stdout, true).'); fwrite(STDERR, '.var_export($stderr, true).'); exit(124);';
            $command = $this->pmssBuildInlinePhpCommand($code);
            $result = \pmssCommandPipedCapture($command, 'channel-characterization', 2, $limit);
            $this->assertSame([
                'rc' => 124, 'stdout' => $limit > 0 ? substr($stdout, -$limit) : $stdout,
                'stderr' => $limit > 0 ? substr($stderr, -$limit) : $stderr,
                'timed_out' => false, 'launch_failed' => false, 'pipe_failed' => false,
            ], $result);
        }
    }

    public function testProcessCloseExitCodeUsesObservedStatusAfterPolling(): void
    {
        $process = proc_open(
            '/bin/bash -lc '.escapeshellarg('exit 7'),
            \pmssProcessPipeDescriptorSpec(),
            $pipes
        );
        $this->assertTrue(is_resource($process), 'expected proc_open handle');

        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }

        $status = null;
        $deadline = microtime(true) + 5.0;
        do {
            $status = proc_get_status($process);
            if (!is_array($status) || empty($status['running'])) {
                break;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);

        $this->assertEquals(7, \pmssProcessCloseExitCode($process, $status));
    }

    public function testRunCommandInheritTtyModeDoesNotBreakCallers(): void
    {
        $rc = \runCommand('true', false, function (string $m): void {}, true);
        $this->assertEquals(0, $rc);
        $output = $GLOBALS['PMSS_LAST_COMMAND_OUTPUT'] ?? null;
        $this->assertTrue(is_array($output));
        $this->assertTrue(array_key_exists('stdout', $output));
        $this->assertTrue(array_key_exists('stderr', $output));
    }

    // The apt/dpkg timeout floor this used to characterize is deleted: it computed
    // max(1200, 1200) and only acted under an env override that LOWERED the deadline.
    // Replaced by CommandTimeoutProcessGroupTest::testNoCommandClassCarriesABespokeTimeout,
    // which asserts the invariant (no class-specific deadline) instead of the carve-out.

    public function testRunCommandAptExecHandlesLeadingEnvAssignments(): void
    {
        $rc = \runCommand(
            'DEBIAN_FRONTEND=noninteractive APT_LISTCHANGES_FRONTEND=none echo apt-get',
            false,
            function (string $m): void {}
        );
        $this->assertEquals(0, $rc);
        $this->assertStringContainsString('apt-get', $GLOBALS['PMSS_LAST_COMMAND_OUTPUT']['stdout'] ?? '');
    }

    public function testCommandBashInvocationPreservesAptEnvExecContract(): void
    {
        $this->pmssWithEnv(['PATH' => '/tmp/pmss-test-bin'], function (): void {
            $bash = \pmssCommandBashInvocation('DEBIAN_FRONTEND=noninteractive apt-get update');

            $this->assertStringContainsAllStrings(['/tmp/pmss-test-bin', 'export PATH=', 'APT_LISTCHANGES_FRONTEND=none', 'UCF_FORCE_CONFOLD=1', 'NEEDRESTART_MODE=a', 'DEBIAN_FRONTEND=noninteractive exec apt-get update'], $bash);
        });
    }

    public function testAptDpkgEnvAssignmentsRejectShellShapedOverrides(): void
    {
        $assignments = \pmssAptDpkgEnvAssignments([
            'DEBIAN_FRONTEND' => 'readline',
            'BAD;KEY' => 'x',
            "BAD\nKEY" => 'x',
            'PMSS_BAD_VALUE' => 'value; reboot',
            'PMSS_SPACE_VALUE' => 'two words',
            'PMSS_ARRAY_VALUE' => ['not' => 'scalar'],
        ]);

        $this->assertSame('readline', $assignments['DEBIAN_FRONTEND']);
        foreach (['BAD;KEY', "BAD\nKEY", 'PMSS_BAD_VALUE', 'PMSS_SPACE_VALUE', 'PMSS_ARRAY_VALUE'] as $key) {
            $this->assertFalse(array_key_exists($key, $assignments), 'Unsafe env override survived: '.str_replace("\n", '\\n', $key));
        }

        $prefix = \pmssAptDpkgEnvPrefix([
            'DEBIAN_FRONTEND' => 'readline',
            'PMSS_BAD_VALUE' => '$(reboot)',
        ]);
        $this->assertStringContainsString('DEBIAN_FRONTEND=readline', $prefix);
        $this->assertStringNotContainsString('$(reboot)', $prefix);
    }

    public function testAptDpkgEnvAssignmentsRejectControlCharacterBoundaries(): void
    {
        $defaultPrefix = 'DEBIAN_FRONTEND=noninteractive APT_LISTCHANGES_FRONTEND=none '
            .'UCF_FORCE_CONFDEF=1 UCF_FORCE_CONFOLD=1 NEEDRESTART_MODE=a';
        $this->assertSame($defaultPrefix, \pmssAptDpkgEnvPrefix());

        foreach (["\n", "\r\n", "\r", "\t", "\0"] as $control) {
            foreach ([
                ['DEBIAN_FRONTEND'.$control, 'readline'],
                [$control.'DEBIAN_FRONTEND', 'readline'],
                ['DEBIAN_FRONTEND', 'readline'.$control],
                ['DEBIAN_FRONTEND', $control.'readline'],
                ['DEBIAN_FRONTEND', $control],
            ] as [$key, $value]) {
                $this->assertFalse(\pmssAptDpkgEnvAssignmentIsSafe($key, $value));
                // Rejected overrides must preserve the default and never enter the shell prefix.
                $this->assertSame($defaultPrefix, \pmssAptDpkgEnvPrefix([$key => $value]));
            }
        }
    }

    public function testAptDpkgEnvAssignmentsPreserveValidScalarOverrides(): void
    {
        $overrides = [
            'DEBIAN_FRONTEND' => 'readline',
            '_PMSS_EMPTY' => '',
            'PMSS_NUMBER' => 42,
            'PMSS_FLOAT' => 1.25,
            'PMSS_PUNCTUATION' => 'AZaz09_@%+=:,./-',
        ];
        $this->assertSame(
            'DEBIAN_FRONTEND=readline APT_LISTCHANGES_FRONTEND=none '
                .'UCF_FORCE_CONFDEF=1 UCF_FORCE_CONFOLD=1 NEEDRESTART_MODE=a '
                .'_PMSS_EMPTY= PMSS_NUMBER=42 PMSS_FLOAT=1.25 PMSS_PUNCTUATION=AZaz09_@%+=:,./-',
            \pmssAptDpkgEnvPrefix($overrides)
        );
    }

    public function testCommandBashInvocationExportsEnvForBareDpkgRecovery(): void
    {
        $bash = \pmssCommandBashInvocation('dpkg --configure -a');

        $this->assertStringContainsAllStrings(['export ', 'DEBIAN_FRONTEND=noninteractive', 'APT_LISTCHANGES_FRONTEND=none', 'UCF_FORCE_CONFDEF=1', 'UCF_FORCE_CONFOLD=1', 'NEEDRESTART_MODE=a', 'exec dpkg --configure -a'], $bash);
    }

    public function testRunCommandTimeoutWritesStructuredTimeoutFireLog(): void
    {
        $timeoutLog = $this->pmssMakeTempFile('pmss-timeout-fire-');
        $rc = null;
        $previousCorrelationId = $GLOBALS['PMSS_CORRELATION_ID_CACHE'] ?? null;

        try {
            $GLOBALS['PMSS_CORRELATION_ID_CACHE'] = null;
            $this->pmssWithEnv([
                'PMSS_COMMAND_TIMEOUT' => '1',
                'PMSS_TIMEOUT_FIRE_LOG' => $timeoutLog,
                'PMSS_CORRELATION_ID' => 'runtime-timeout-test',
            ], function () use (&$rc): void {
                $rc = \runCommand('php -r '.escapeshellarg('sleep(2);'), false, function (string $m): void {});
            });
        } finally {
            $GLOBALS['PMSS_CORRELATION_ID_CACHE'] = $previousCorrelationId;
        }

        $this->assertEquals(124, $rc);
        $data = pmssJsonLineFileLast($timeoutLog);
        $this->assertTrue(is_array($data), 'expected timeout-fire JSON payload');
        $this->assertEquals('timeout_fired', $data['event'] ?? '');
        $this->assertStringContainsString('php -r', $data['command'] ?? '');
        $this->assertEquals(1, $data['intended_seconds'] ?? 0);
        $this->assertEquals(124, $data['exit_status'] ?? 0);
        $this->assertEquals('SIGTERM', $data['signal'] ?? '');
        $this->assertEquals('runtime-timeout-test', $data['correlation_id'] ?? '');
        $this->assertTrue(($data['actual_seconds'] ?? 0) >= 1.0);
    }

    public function testRuntimeLockPathRejectsTraversalBasenames(): void
    {
        $this->assertThrowsRuntime(static function (): void {
            \pmssRuntimeLockPath('../escape.lock');
        }, 'Unsafe runtime lock basename');
        $this->assertThrowsRuntime(static function (): void {
            \pmssRuntimeLockPath("pmss-bad\nlock");
        }, 'Unsafe runtime lock basename');
    }

    public function testRuntimeLockPathKeepsValidBasename(): void
    {
        $path = \pmssRuntimeLockPath('pmss-runtime-test.lock');
        $this->assertSame(\pmssRuntimeLockDir().'/pmss-runtime-test.lock', $path);
    }

    public function testRuntimeLockDirIsPrivateToItsOwner(): void
    {
        $base = $this->pmssMakeTempDir('pmss-runtime-lockdir-');
        $this->pmssWithEnv(['PMSS_RUNTIME_LOCK_DIR' => $base.'/fresh/locks'], function () use ($base): void {
            $this->assertSame($base.'/fresh/locks', \pmssRuntimeLockDir());
            clearstatcache();
            $this->assertSame(0700, fileperms($base.'/fresh/locks') & 0777, 'new lock dir must be 0700');
            $this->assertSame(0755 & ~umask(), fileperms($base.'/fresh') & 0777, 'parent is created with the traversable 0755 mode');

            mkdir($base.'/loose', 0755);
            chmod($base.'/loose', 0755);
            putenv('PMSS_RUNTIME_LOCK_DIR='.$base.'/loose');
            \pmssRuntimeLockDir();
            clearstatcache();
            $this->assertSame(0700, fileperms($base.'/loose') & 0777, 'an existing looser lock dir is tightened to 0700');
        });
    }

    public function testRuntimeLockDirDefaultsToRootOwnedRunTree(): void
    {
        $this->pmssWithEnv(['PMSS_RUNTIME_LOCK_DIR' => null], function (): void {
            $this->assertSame('/run/pmss/locks', \pmssRuntimeLockDir());
        });
    }

    public function testRuntimeLockAcquireRejectsNulBytePathFailSoft(): void
    {
        $busy = null;
        $path = $this->pmssMakeTempDir('pmss-runtime-lock-').'/lock';

        $this->assertFalse(\pmssLockFileAcquire($path."\0suffix", true, 'c', true, true, $busy));
        $this->assertFalse($busy);
    }

    public function testRuntimeLockAcquireRejectsSymlinkedLockPathFailSoft(): void
    {
        $tempDir = $this->pmssMakeTempDir('pmss-runtime-lock-');
        $target = $this->pmssWriteFile($tempDir.'/target', '');
        $lockPath = $tempDir.'/lock';
        $this->pmssCreateSymlinkOrSkip($target, $lockPath);

        $this->assertFalse(\pmssLockFileAcquire($lockPath, true, 'c', false, true));
    }

    public function testRuntimeLockHandleWritePidReportsWriteResult(): void
    {
        $path = $this->pmssMakeTempDir('pmss-runtime-lock-pid-').'/lock';
        $handle = fopen($path, 'c+');
        $this->assertTrue(is_resource($handle));

        try {
            $this->assertTrue(\pmssLockHandleWritePid($handle));
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        $this->assertSame((string) getmypid(), (string) file_get_contents($path));
        $this->assertFalse(\pmssLockHandleWritePid(false));
    }

    public function testReadRegularFileIntParsesDigitsAndRejectsUnsafeInputs(): void
    {
        $symlinkDir = $this->pmssMakeTempDir('pmss-runtime-int-');
        $symlinkPath = $symlinkDir.'/port';
        $this->pmssCreateSymlinkOrSkip($this->pmssWriteFile($symlinkDir.'/target', "123\n"), $symlinkPath);

        foreach ([
            'digits' => [$this->pmssWriteFile($this->pmssMakeTempDir('pmss-runtime-int-').'/port', "123\n"), 123],
            'maximum integer' => [$this->pmssWriteFile($this->pmssMakeTempDir('pmss-runtime-int-').'/port', (string) PHP_INT_MAX), PHP_INT_MAX],
            'oversized integer' => [$this->pmssWriteFile($this->pmssMakeTempDir('pmss-runtime-int-').'/port', (string) PHP_INT_MAX.'0'), 99],
            'leading zeroes' => [$this->pmssWriteFile($this->pmssMakeTempDir('pmss-runtime-int-').'/port', str_repeat('0', 32).'123'), 123],
            'zero' => [$this->pmssWriteFile($this->pmssMakeTempDir('pmss-runtime-int-').'/port', '0000'), 0],
            'non-digit content' => [$this->pmssWriteFile($this->pmssMakeTempDir('pmss-runtime-int-').'/port', "123oops\n"), 99],
            'symlinked file' => [$symlinkPath, 99],
        ] as $label => [$path, $expected]) {
            $this->assertEquals($expected, \pmssReadRegularFileInt($path, 99), $label);
        }
    }

    public function testMeminfoReaderPreservesRepresentableFieldsAndMiB(): void
    {
        $path = $this->pmssMakeTempFile('pmss-meminfo-');
        $contents = "MemTotal:       1048576 kB\nMemFree:\t000512 kB\nHugePages_Total: 0\n"
            .'MaxField: '.PHP_INT_MAX." kB\nPaddedMax: 000".PHP_INT_MAX."\n"
            ."MemFree: 1024 kB\ninvalid row\nSigned: -1 kB\nBlank:\n";
        $this->assertSame(strlen($contents), file_put_contents($path, $contents));
        $this->assertSame([
            'MemTotal' => 1048576, 'MemFree' => 1024, 'HugePages_Total' => 0,
            'MaxField' => PHP_INT_MAX, 'PaddedMax' => PHP_INT_MAX,
        ], \pmssProcMeminfoFieldsRead($path));
        $this->assertSame(1024, \pmssProcMeminfoTotalMiBRead($path));
    }

    public function testMeminfoReaderOmitsOverflowWithoutLosingOtherFields(): void
    {
        $path = $this->pmssMakeTempFile('pmss-meminfo-');
        foreach ([substr((string) PHP_INT_MAX, 0, -1).'8', (string) PHP_INT_MAX.'0',
            '000'.PHP_INT_MAX.'0', str_repeat('9', 1000)] as $overflow) {
            $contents = "MemFree: 512 kB\nMemTotal: ".$overflow." kB\nMemFree: ".$overflow." kB\n";
            $this->assertSame(strlen($contents), file_put_contents($path, $contents));
            $this->assertSame(['MemFree' => 512], \pmssProcMeminfoFieldsRead($path));
            $this->assertSame(0, \pmssProcMeminfoTotalMiBRead($path));
            $validTotal = "MemTotal: 2048 kB\n";
            $this->assertSame(strlen($validTotal), file_put_contents($path, $validTotal, FILE_APPEND));
            $this->assertSame(['MemFree' => 512, 'MemTotal' => 2048], \pmssProcMeminfoFieldsRead($path));
            $this->assertSame(2, \pmssProcMeminfoTotalMiBRead($path));
        }
    }

    public function testMeminfoReaderKeepsEmptyAndUnreadableFallbacks(): void
    {
        $path = $this->pmssMakeTempFile('pmss-meminfo-');
        foreach (['', "invalid\nMemTotal: nope\n"] as $contents) {
            $this->pmssWriteFile($path, $contents);
            $this->assertSame([], \pmssProcMeminfoFieldsRead($path));
            $this->assertSame(0, \pmssProcMeminfoTotalMiBRead($path));
        }
        foreach ([$path.'/missing', $path."\0invalid"] as $missing) {
            $this->assertSame([], \pmssProcMeminfoFieldsRead($missing));
            $this->assertSame(0, \pmssProcMeminfoTotalMiBRead($missing));
        }
    }

    public function testSnapshotLogTaskKeepsLifecycleContract(): void
    {
        $logPath = $this->pmssMakeTempPath('pmss-runtime-snapshot-', '.log');
        $runtime = var_export(dirname(__DIR__, 3).'/lib/runtime.php', true);
        $script = "require {$runtime}; \$logPath=getenv('PMSS_TEST_SNAPSHOT_LOG'); \$rc=pmssRunSnapshotLogTask('snapshot-test.php','PMSS_TEST_SNAPSHOT_LOG','/tmp/unused.log',static function(\$handle,string \$timestamp): int { pmssSnapshotWriteLine(\$handle,\$timestamp.' SNAPSHOT_BEGIN'); pmssSnapshotWriteWarn(\$handle,\$timestamp,'sample_warn',['rc'=>2],['alpha','beta']); return 7; }); echo json_encode(['rc'=>\$rc,'exists'=>is_file(\$logPath),'mode'=>is_file(\$logPath)?sprintf('%04o',fileperms(\$logPath)&0777):'','body'=>is_file(\$logPath)?file_get_contents(\$logPath):'']);";
        $result = $this->pmssRunInlinePhpJson($script, ['PMSS_TEST_SNAPSHOT_LOG' => $logPath]);
        if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
            $this->assertEquals(['rc' => 1, 'exists' => false, 'mode' => '', 'body' => ''], $result);
            return;
        }
        $this->assertEquals([7, true, '0600'], [$result['rc'], $result['exists'], $result['mode']]);
        $this->assertStringContainsAllStrings([' SNAPSHOT_BEGIN', ' WARN sample_warn rc=2 msg=alpha beta'], $result['body']);
    }

    public function testSnapshotLockFailureSkipsCallbackAndRestoresLifecycle(): void
    {
        // Isolate native-call stubs in a child namespace; use real temporary files
        // and locks on success, without requiring the development suite to be root.
        $runtime = var_export(dirname(__DIR__, 2).'/runtime.php', true);
        $script = <<<'PHP'
namespace SnapshotFixture;
function posix_geteuid() { return 0; }
function function_exists($name) {
    return $name === 'flock' && getenv('PMSS_TEST_SNAPSHOT_CASE') === 'unavailable'
        ? false : \function_exists($name);
}
function fopen($path, $mode) {
    return $GLOBALS['snapshotHandle'] = \fopen($path, $mode);
}
function chmod($path, $mode) {
    return getenv('PMSS_TEST_SNAPSHOT_CASE') === 'chmod_failed' ? false : \chmod($path, $mode);
}
function flock($handle, $operation) {
    $GLOBALS['snapshotLockOperation'] = $operation;
    return getenv('PMSS_TEST_SNAPSHOT_CASE') === 'failed' ? false : \flock($handle, $operation);
}
PHP;
        $script .= "require {$runtime};".$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/snapshot.php', 'SnapshotFixture');
        $script .= <<<'PHP'
$case = getenv('PMSS_TEST_SNAPSHOT_CASE');
$path = getenv('PMSS_TEST_SNAPSHOT_LOG');
$before = umask(0027);
$called = false;
$result = null;
$exception = '';
try {
    $result = pmssRunSnapshotLogTask('snapshot-test.php', 'PMSS_TEST_SNAPSHOT_LOG', $path,
        static function ($handle, string $timestamp) use (&$called, $case): int {
            $called = true;
            if ($case === 'closed' || $case === 'closed_throw') {
                fclose($handle);
                if ($case === 'closed_throw') throw new \RuntimeException('snapshot callback failed');
                return 7;
            }
            if ($case === 'throw') throw new \RuntimeException('snapshot callback failed');
            pmssSnapshotWriteLine($handle, 'snapshot payload');
            return $case === 'nonzero' ? 7 : 0;
        });
} catch (\RuntimeException $error) {
    $exception = $error->getMessage();
}
echo json_encode([$result, $called, is_resource($GLOBALS['snapshotHandle']), umask(),
    file_get_contents($path), $exception, $GLOBALS['snapshotLockOperation'] ?? null]);
umask($before);
PHP;
        foreach (['chmod_failed', 'failed', 'success', 'nonzero', 'throw', 'unavailable', 'closed', 'closed_throw'] as $case) {
            $path = $this->pmssWriteFile($this->pmssMakeTempFile('pmss-snapshot-lock-'), "previous snapshot\n");
            $expectedBody = "previous snapshot\n";
            $throws = in_array($case, ['throw', 'closed_throw'], true);
            if (!in_array($case, ['chmod_failed', 'failed', 'throw', 'closed', 'closed_throw'], true)) $expectedBody .= "snapshot payload\n";
            $this->assertSame([
                $throws ? null : (in_array($case, ['chmod_failed', 'failed'], true) ? 1 : (in_array($case, ['nonzero', 'closed'], true) ? 7 : 0)),
                !in_array($case, ['chmod_failed', 'failed'], true), false, 0027, $expectedBody,
                $throws ? 'snapshot callback failed' : '',
                in_array($case, ['chmod_failed', 'unavailable'], true) ? null : LOCK_EX,
            ], $this->pmssRunInlinePhpJson($script, [
                'PMSS_TEST_SNAPSHOT_CASE' => $case, 'PMSS_TEST_SNAPSHOT_LOG' => $path,
            ]), $case);
        }
    }

    public function testSnapshotWarnNormalizesControlCharacters(): void
    {
        $handle = fopen('php://temp', 'w+');
        $this->assertTrue(is_resource($handle), 'expected temp stream');

        try {
            \pmssSnapshotWriteWarn($handle, '2026-05-24T00:00:00', "bad\ncode", [
                "bad\nkey" => "alpha\nbeta\tgamma",
                'empty' => '',
            ]);
            rewind($handle);
            $body = stream_get_contents($handle);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        $this->assertSame("2026-05-24T00:00:00 WARN bad_code bad_key=alpha beta gamma\n", $body);
    }

    // Note: logMessage() in lib/update.php targets a fixed log location; avoid writing system logs here.

    /** Cover leading, trailing, repeated, and embedded NULs with harmless command prefixes. */
    private function commandNulInputs(): array
    {
        return ["\0", "\0printf SHOULD_NOT_RUN", "printf SHOULD_NOT_RUN\0", "printf SHOULD_NOT_RUN\0; exit 9", "printf 'SHOULD\0NOT_RUN'", "printf SHOULD_NOT_RUN\0\0"];
    }

    private function withRuntimeArgv(array $argv, callable $callback): void
    {
        $originalGlobalArgv = $GLOBALS['argv'] ?? null;
        $originalServerArgv = $_SERVER['argv'] ?? null;
        $GLOBALS['argv'] = $argv;
        $_SERVER['argv'] = $argv;

        try {
            $callback();
        } finally {
            if ($originalGlobalArgv === null) {
                unset($GLOBALS['argv']);
            } else {
                $GLOBALS['argv'] = $originalGlobalArgv;
            }

            if ($originalServerArgv === null) {
                unset($_SERVER['argv']);
            } else {
                $_SERVER['argv'] = $originalServerArgv;
            }
        }
    }
}
