<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/runtime/system.php';
require_once dirname(__DIR__, 2).'/runtime/commandProcess.php';
require_once dirname(__DIR__, 2).'/runtime.php';

class RuntimeStreamSafetyTest extends TestCase
{
    public function testStreamWriterRejectsInvalidHandlesWithoutConsumingResources(): void
    {
        $closed = fopen('php://memory', 'w+');
        fclose($closed);
        $context = stream_context_create();
        $process = proc_open('exit 7', [], $pipes);
        $this->assertTrue(is_resource($process));
        try {
            foreach ([null, false, 0, '', [], new \stdClass(), $closed, $context, $process] as $handle) {
                $this->pmssAssertNoPhpWarnings(function () use ($handle): void {
                    $this->assertFalse(\pmssStreamWriteAll($handle, 'payload'));
                    // Empty buffers have always succeeded without inspecting the handle.
                    $this->assertTrue(\pmssStreamWriteAll($handle, ''));
                });
            }
            $this->assertSame('stream-context', get_resource_type($context));
            $this->assertSame('process', get_resource_type($process));
        } finally {
            $exitCode = proc_close($process);
        }
        $this->assertSame(7, $exitCode);
    }

    public function testStreamWriterStopsWhenPartialWriteClosesHandle(): void
    {
        // A recording writer closes its own fixture stream after accepting one byte.
        $script = <<<'PHP'
namespace StreamClosedWriteFixture;
function fwrite($handle, $bytes) {
    ++$GLOBALS['writes'];
    \fwrite($handle, substr($bytes, 0, 1));
    \fclose($handle);
    return 1;
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/filesystemStream.php', 'StreamClosedWriteFixture');
        $script .= <<<'PHP'
$GLOBALS['writes'] = 0;
$handle = fopen('php://memory', 'w+');
$result = pmssStreamWriteAll($handle, 'payload');
echo json_encode([$result, $GLOBALS['writes'], is_resource($handle)]);
PHP;
        $this->assertSame([false, 1, false], $this->pmssRunInlinePhpJson($script));
    }

    public function testSnapshotRestoresUmaskWhenClosingThrows(): void
    {
        // Isolate injected close failures and the process-wide umask from the runner.
        $runtime = var_export(dirname(__DIR__, 2).'/runtime.php', true);
        $script = <<<'PHP'
namespace SnapshotCloseFixture;
function posix_geteuid() { return 0; }
function fclose($handle) {
    ++$GLOBALS['closeCalls'];
    \fclose($handle);
    if ($GLOBALS['closeFailure'] !== null) {
        throw $GLOBALS['closeFailure'];
    }
    return true;
}
PHP;
        $script .= \pmssTestingFunctionExport('pmssTestingOperationCapture', 'SnapshotCloseFixture');
        $script .= "require {$runtime};".$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/snapshot.php', 'SnapshotCloseFixture');
        $script .= <<<'PHP'
[$closeType, $callbackType, $mask] = json_decode(getenv('PMSS_TEST_SNAPSHOT_CLOSE'), true);
$GLOBALS['closeFailure'] = $closeType === '' ? null : new $closeType('close failure');
$callbackFailure = $callbackType === '' ? null : new $callbackType('callback failure');
$GLOBALS['closeCalls'] = 0;
$originalMask = umask($mask);
$stream = null;
try {
    [$result, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\pmssRunSnapshotLogTask',
        ['snapshot-test.php', 'PMSS_TEST_SNAPSHOT_UNUSED',
            getenv('PMSS_TEST_SNAPSHOT_LOG'), static function ($handle) use (&$stream, $callbackFailure): int {
                $stream = $handle;
                pmssSnapshotWriteLine($handle, 'snapshot');
                if ($callbackFailure !== null) {
                    throw $callbackFailure;
                }
                return 7;
            }]);
    echo json_encode([$result, $caught === ($GLOBALS['closeFailure'] ?? $callbackFailure),
        umask(), $GLOBALS['closeCalls'], is_resource($stream),
        file_get_contents(getenv('PMSS_TEST_SNAPSHOT_LOG'))]);
} finally {
    umask($originalMask);
}
PHP;
        $root = $this->pmssMakeTempDir('pmss-snapshot-close-');
        foreach (['', 'RuntimeException', 'Error'] as $closeType) {
            foreach (['', 'RuntimeException', 'Error'] as $callbackType) {
                foreach ([0, 0027, 0077] as $mask) {
                    $path = $this->pmssWriteFile($root.'/snapshot.log', '');
                    $this->assertSame([
                        $closeType === '' && $callbackType === '' ? 7 : null,
                        true, $mask, 1, false, "snapshot\n",
                    ], $this->pmssRunInlinePhpJson($script, [
                        'PMSS_TEST_SNAPSHOT_CLOSE' => json_encode([$closeType, $callbackType, $mask]),
                        'PMSS_TEST_SNAPSHOT_LOG' => $path,
                        'PMSS_TEST_SNAPSHOT_UNUSED' => '',
                    ]));
                }
            }
        }
    }

    public function testSnapshotLogPathsFailSoftBeforeFilesystemChanges(): void
    {
        // Stub only the root check in a child process; all file operations are real.
        $runtime = var_export(dirname(__DIR__, 2).'/runtime.php', true);
        $script = 'namespace SnapshotPathFixture; function posix_geteuid() { return 0; }';
        $script .= "require {$runtime};".$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/snapshot.php', 'SnapshotPathFixture');
        $script .= <<<'PHP'
$root = getenv('PMSS_TEST_SNAPSHOT_ROOT');
$path = base64_decode(getenv('PMSS_TEST_SNAPSHOT_PATH'));
putenv('PMSS_TEST_SNAPSHOT_OVERRIDE');
if (getenv('PMSS_TEST_SNAPSHOT_USE_OVERRIDE') === '1') {
    putenv('PMSS_TEST_SNAPSHOT_OVERRIDE='.$path);
    $path = $root.'/unused.log';
}
$before = umask(0027);
$called = false;
try {
    $rc = pmssRunSnapshotLogTask('snapshot-test.php', 'PMSS_TEST_SNAPSHOT_OVERRIDE', $path,
        static function ($handle) use (&$called): int {
            $called = true;
            pmssSnapshotWriteLine($handle, 'new snapshot');
            return 7;
        });
    echo json_encode([$rc, $called, umask(), file_get_contents($root.'/snapshot.log'),
        file_exists($root.'/missing'), file_exists($root.'/unused.log')]);
} finally {
    umask($before);
}
PHP;
        $root = $this->pmssMakeTempDir('pmss-snapshot-path-');
        $path = $root.'/snapshot.log';
        foreach (['', "\0", "\0".$path, $path."\0", $path."\0suffix",
            $root."/missing/snapshot\0.log", $root."/missing\0/snapshot.log"] as $invalid) {
            $this->pmssWriteFile($path, "previous snapshot\n");
            $this->assertSame([1, false, 0027, "previous snapshot\n", false, false],
                $this->pmssRunInlinePhpJson($script, [
                    'PMSS_TEST_SNAPSHOT_ROOT' => $root,
                    'PMSS_TEST_SNAPSHOT_PATH' => base64_encode($invalid),
                    'PMSS_TEST_SNAPSHOT_USE_OVERRIDE' => '0',
                ]));
        }
        // Defaults and env overrides keep append bytes, callback status, and slash normalization.
        foreach (['0', '1'] as $override) {
            foreach ([$path, $path.'/'] as $valid) {
                $this->pmssWriteFile($path, "previous snapshot\n");
                $this->assertSame([7, true, 0027, "previous snapshot\nnew snapshot\n", false, false],
                    $this->pmssRunInlinePhpJson($script, [
                        'PMSS_TEST_SNAPSHOT_ROOT' => $root,
                        'PMSS_TEST_SNAPSHOT_PATH' => base64_encode($valid),
                        'PMSS_TEST_SNAPSHOT_USE_OVERRIDE' => $override,
                    ]));
            }
        }
    }

    public function testSnapshotRejectsRedirectedAndNonRegularLogTargets(): void
    {
        $runtime = var_export(dirname(__DIR__, 2).'/runtime.php', true);
        $script = 'namespace SnapshotTargetFixture; function posix_geteuid() { return 0; }';
        $script .= "require {$runtime};".$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/snapshot.php', 'SnapshotTargetFixture');
        $script .= <<<'PHP'
$called = false;
$rc = pmssRunSnapshotLogTask('snapshot-test.php', 'PMSS_TEST_SNAPSHOT_TARGET',
    getenv('PMSS_TEST_SNAPSHOT_TARGET'), static function () use (&$called): int {
        $called = true;
        return 7;
    });
echo json_encode([$rc, $called]);
PHP;
        $root = $this->pmssMakeTempDir('pmss-snapshot-target-');
        $target = $this->pmssWriteFile($root.'/existing.log', "previous snapshot\n");
        $link = $root.'/linked.log';
        $linkedDir = $root.'/linked-dir';
        mkdir($root.'/logs');
        symlink($target, $link);
        symlink($root.'/logs', $linkedDir);
        foreach ([$link, $linkedDir.'/new.log', $root.'/logs', $root.'/missing/../new.log'] as $path) {
            $this->assertSame([1, false], $this->pmssRunInlinePhpJson($script, [
                'PMSS_TEST_SNAPSHOT_TARGET' => $path,
            ]));
            $this->assertSame("previous snapshot\n", file_get_contents($target));
            $this->assertFalse(file_exists($root.'/logs/new.log'));
            $this->assertFalse(file_exists($root.'/missing'));
        }
    }

    public function testSnapshotWritersIgnoreInvalidAndClosedHandles(): void
    {
        $closed = fopen('php://memory', 'w+');
        fclose($closed);
        $context = stream_context_create();
        $process = proc_open('exit 7', [], $pipes);
        $this->assertTrue(is_resource($process));
        try {
            foreach ([null, false, 0, '', [], new \stdClass(), $closed, $context, $process] as $handle) {
                $this->pmssAssertNoPhpWarnings(function () use ($handle): void {
                    $this->assertSame(null, \pmssSnapshotWriteLine($handle, 'payload'));
                    $this->assertSame(null, \pmssSnapshotWriteWarn($handle, 'timestamp', 'warning'));
                });
            }
            $this->assertSame('stream-context', get_resource_type($context));
            $this->assertSame('process', get_resource_type($process));
        } finally {
            $exitCode = proc_close($process);
        }
        $this->assertSame(7, $exitCode);
    }

    public function testSnapshotWritersPreserveBytesAndLeaveStreamsOpen(): void
    {
        foreach (['php://memory', 'php://temp'] as $path) {
            $handle = fopen($path, 'w+');
            try {
                $this->assertTrue(\pmssStreamWriteAll($handle, ''));
                foreach (['', 'payload', "binary\0bytes", "two\nlines", "already terminated\n"] as $line) {
                    $this->assertSame(null, \pmssSnapshotWriteLine($handle, $line));
                }
                \pmssSnapshotWriteWarn($handle, 'timestamp', "bad\ncode", ['rc' => 7]);
                rewind($handle);
                $this->assertSame("\npayload\nbinary\0bytes\ntwo\nlines\nalready terminated\n\ntimestamp WARN bad_code rc=7\n", stream_get_contents($handle));
            } finally {
                fclose($handle);
            }
        }
    }

    public function testSnapshotShortWritesFinishOrStopWithoutRetryingFailures(): void
    {
        // Inject fwrite results in a child namespace; accepted bytes use a real memory stream.
        $script = <<<'PHP'
namespace SnapshotWriteFixture;
function fwrite($handle, $bytes) {
    $GLOBALS['requests'][] = $bytes;
    if ($GLOBALS['limits'] === []) {
        throw new \RuntimeException('Unexpected write retry');
    }
    $limit = array_shift($GLOBALS['limits']);
    return $limit === false ? false : \fwrite($handle, substr($bytes, 0, $limit));
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/filesystemStream.php', 'SnapshotWriteFixture');
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/snapshot.php', 'SnapshotWriteFixture');
        $script .= <<<'PHP'
[$mode, $line, $GLOBALS['limits']] = json_decode(getenv('PMSS_TEST_SNAPSHOT_WRITE'), true);
$GLOBALS['requests'] = [];
$handle = fopen('php://memory', 'w+');
try {
    $result = $mode === 'stream' ? pmssStreamWriteAll($handle, $line."\n") : pmssSnapshotWriteLine($handle, $line);
    rewind($handle);
    echo json_encode([$result, stream_get_contents($handle), $GLOBALS['requests'], is_resource($handle)]);
} finally {
    fclose($handle);
}
PHP;
        foreach ([
            ['abc', [4], "abc\n", ["abc\n"]],
            ['abc', [1, 2, 1], "abc\n", ["abc\n", "bc\n", "\n"]],
            ['', [1], "\n", ["\n"]],
            ["a\0b", [2, 2], "a\0b\n", ["a\0b\n", "b\n"]],
            ["a\n", [1, 1, 1], "a\n\n", ["a\n\n", "\n\n", "\n"]],
            ['abc', [0], '', ["abc\n"]],
            ['abc', [false], '', ["abc\n"]],
            ['abc', [2, 0], 'ab', ["abc\n", "c\n"]],
            ['abc', [2, false], 'ab', ["abc\n", "c\n"]],
        ] as [$line, $limits, $expected, $requests]) {
            foreach (['stream', 'snapshot'] as $mode) {
                $result = $mode === 'stream' ? $expected === $line."\n" : null;
                $this->assertSame([$result, $expected, $requests, true], $this->pmssRunInlinePhpJson($script, [
                    'PMSS_TEST_SNAPSHOT_WRITE' => json_encode([$mode, $line, $limits]),
                ]));
            }
        }
    }

    public function testProcessCloseRejectsOtherHandlesWithoutConsumingThem(): void
    {
        $stream = fopen('php://memory', 'w+');
        $closed = fopen('php://memory', 'w+');
        fclose($closed);
        $context = stream_context_create();
        fwrite($stream, 'sentinel');
        try {
            foreach ([null, false, 0, '', [], new \stdClass(), $closed, $stream, $context] as $invalid) {
                foreach ([null, false, 'status', [], ['exitcode' => -1], ['exitcode' => '7'], ['exitcode' => true]] as $status) {
                    $this->pmssAssertNoPhpWarnings(function () use ($invalid, $status): void {
                        $this->assertSame(-1, \pmssProcessCloseExitCode($invalid, $status));
                    });
                }
                foreach ([0, 7, 255] as $exitCode) {
                    $this->assertSame($exitCode, \pmssProcessCloseExitCode($invalid, ['exitcode' => $exitCode]));
                }
            }
            // Failed cleanup must not consume or close a caller-owned stream.
            $this->assertSame(8, ftell($stream));
            rewind($stream);
            $this->assertSame('sentinel', stream_get_contents($stream));
            $this->assertSame('stream-context', get_resource_type($context));
        } finally {
            fclose($stream);
        }
    }

    public function testProcessClosePreservesNativeExitCodesAndClosedHandleFallback(): void
    {
        foreach ([0, 7, 255] as $exitCode) {
            $process = proc_open('exit '.$exitCode, [], $pipes);
            $this->assertTrue(is_resource($process));
            try {
                $this->assertSame($exitCode, \pmssProcessCloseExitCode($process, ['exitcode' => 42]));
                $this->assertSame(false, is_resource($process));
                $this->assertSame(-1, \pmssProcessCloseExitCode($process));
                $this->assertSame($exitCode, \pmssProcessCloseExitCode($process, ['exitcode' => $exitCode]));
            } finally {
                if (is_resource($process)) {
                    proc_close($process);
                }
            }
        }
    }

    public function testInvalidValuesRetainTheRequestedFallback(): void
    {
        foreach ([null, false, 0, '', 'STDOUT', [], new \stdClass()] as $value) {
            $this->assertSame(false, \pmssStreamIsTty($value));
            $this->assertSame(true, \pmssStreamIsTty($value, true));
        }
    }

    public function testProcessResourceUsesFallbackWithoutClosingProcess(): void
    {
        $process = proc_open('true', [], $pipes);
        $this->assertTrue(is_resource($process));
        try {
            $this->assertSame(false, \pmssStreamIsTty($process));
            $this->assertSame(true, \pmssStreamIsTty($process, true));
            $this->assertSame('process', get_resource_type($process));
        } finally {
            proc_close($process);
        }
    }

    public function testClosedStreamUsesFallback(): void
    {
        $stream = fopen('php://memory', 'w+');
        $this->assertTrue(is_resource($stream));
        fclose($stream);
        $this->assertSame(false, \pmssStreamIsTty($stream));
        $this->assertSame(true, \pmssStreamIsTty($stream, true));
    }

    public function testOpenStreamsRetainNativeDetectionAndContents(): void
    {
        foreach (['php://memory', 'php://temp'] as $path) {
            $stream = fopen($path, 'w+');
            $this->assertTrue(is_resource($stream));
            try {
                fwrite($stream, 'sentinel');
                $position = ftell($stream);
                foreach ([false, true] as $fallback) {
                    $expected = function_exists('stream_isatty') ? @stream_isatty($stream)
                        : (function_exists('posix_isatty') ? @posix_isatty($stream) : $fallback);
                    $this->assertSame($expected, \pmssStreamIsTty($stream, $fallback));
                    $this->assertSame($position, ftell($stream));
                }
                rewind($stream);
                $this->assertSame('sentinel', stream_get_contents($stream));
            } finally {
                fclose($stream);
            }
        }
    }
}
