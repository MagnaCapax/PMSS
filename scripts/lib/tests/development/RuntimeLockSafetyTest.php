<?php
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/runtime.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';
require_once __DIR__.'/../common/CounterStateStream.php';
require_once __DIR__.'/../common/LockLifecycleStream.php';

class RuntimeLockSafetyTest extends TestCase
{
    public function testInodeSnapshotsPreserveStrictComparisonAndIgnoreUnrelatedFields(): void
    {
        $identity = ['dev' => 7, 'ino' => 19];
        foreach ([
            [$identity, true],
            [['dev' => 8, 'ino' => 19], false],
            [['dev' => 7, 'ino' => 20], false],
            [['dev' => '7', 'ino' => 19], false],
            [['dev' => 7, 'ino' => '19'], false],
            [['dev' => 7], false],
            [['ino' => 19], false],
            [$identity + ['uid' => 123, 'mode' => 0100600, 'size' => 0], true],
        ] as [$snapshot, $expected]) {
            $this->assertSame($expected, \pmssFilesystemStatSameInode($identity, $snapshot));
            $this->assertSame($expected, \pmssFilesystemStatSameInode($snapshot, $identity));
        }
        // Supplied stream snapshots historically compare absent fields as null.
        $this->assertTrue(\pmssFilesystemStatSameInode([], ['dev' => null, 'ino' => null]));
        $this->assertTrue(\pmssFilesystemStatSameInode(['dev' => 0, 'ino' => 0], ['dev' => 0, 'ino' => 0]));
    }

    public function testLockLifecycleClosesStreamsWhenBoundariesThrow(): void
    {
        $this->assertTrue(stream_wrapper_register('pmsslocklifecycle', LockLifecycleStream::class));
        try {
            foreach (['stat', 'lock', 'unlock'] as $phase) {
                foreach ([new \RuntimeException('lock failure'), new \Error('lock failure')] as $expected) {
                    foreach ([true, false] as $closeOnBusy) {
                        LockLifecycleStream::$failure = $phase;
                        LockLifecycleStream::$throwable = $expected;
                        $handle = false;
                        try {
                            [, $caught] = \pmssTestingOperationCapture(static function () use (&$handle, $closeOnBusy): void {
                                $handle = \pmssLockFileAcquire('pmsslocklifecycle://lock', true, 'c', false, $closeOnBusy);
                                \pmssLockHandleRelease($handle);
                            });
                        } finally {
                            // Check before fixture cleanup so leaked handles cannot pass.
                            $closed = LockLifecycleStream::$last->closed;
                            if (is_resource($handle)) fclose($handle);
                        }
                        $this->assertSame($expected, $caught, 'The original throwable must propagate');
                        $this->assertTrue($closed, 'Stream must close after '.$phase.' throws');
                    }
                }
            }
        } finally {
            LockLifecycleStream::$failure = null;
            LockLifecycleStream::$throwable = null;
            LockLifecycleStream::$last = null;
            stream_wrapper_unregister('pmsslocklifecycle');
        }
    }

    public function testPidWriterStopsAtFailedIoBoundary(): void
    {
        $this->assertTrue(stream_wrapper_register('pmsslockpid', CounterStateStream::class));
        try {
            foreach (['seek', 'truncate', 'write', 'short', 'flush', 'success'] as $failure) {
                $handle = fopen('pmsslockpid://'.$failure, 'w+');
                $stream = stream_get_meta_data($handle)['wrapper_data'];
                try {
                    $this->assertSame($failure === 'success', \pmssLockHandleWritePid($handle));
                    $this->assertTrue(is_resource($handle), 'The caller retains the stream on every result');
                    $this->assertSame('seek', $stream->events[0]);
                    $this->assertSame(in_array($failure, ['flush', 'success'], true), in_array('flush', $stream->events, true));
                    if (in_array($failure, ['seek', 'truncate'], true)) {
                        $this->assertSame('previous state', $stream->contents);
                        $this->assertFalse(in_array('write', $stream->events, true));
                    }
                    if ($failure === 'seek') {
                        $this->assertSame(['seek'], $stream->events);
                    }
                    if ($failure === 'success') {
                        $this->assertSame((string) getmypid(), $stream->contents);
                    }
                } finally {
                    fclose($handle);
                }
            }
        } finally {
            stream_wrapper_unregister('pmsslockpid');
        }
    }

    public function testRuntimeLockPathPreservesNormalizationAndRejections(): void
    {
        // The lock root is this test's own directory, so the host's /run/pmss/locks is never created or re-moded.
        $root = $this->pmssMakeTempDir('pmss-runtime-lock-path-', 0700);
        $this->pmssWithEnv(['PMSS_RUNTIME_LOCK_DIR' => $root], function () use ($root): void {
            foreach (['job.lock', '/job.lock', '///job.lock', ' spaced.lock ', '.hidden'] as $name) {
                $this->assertSame($root.'/'.ltrim($name, '/'), \pmssRuntimeLockPath($name));
            }
            foreach (['', '/', '.', '..', '/..', 'a/b', "bad\nlock", "bad\rlock", "bad\0lock"] as $name) {
                $this->assertThrowsRuntime(static function () use ($name): void {
                    \pmssRuntimeLockPath($name);
                }, 'Unsafe runtime lock basename');
            }
        });
    }

    public function testRuntimeLockDirRejectsRedirectedOrUnusableOverrides(): void
    {
        $root = $this->pmssMakeTempDir('pmss-runtime-lock-root-');
        $realDir = $root.'/real';
        $this->assertTrue(mkdir($realDir, 0700));
        $link = $root.'/redirect';
        $this->assertTrue(symlink($realDir, $link));
        $file = $this->pmssWriteFile($root.'/occupied', 'keep');

        foreach ([$link, $file, '///'] as $unsafe) {
            $this->pmssWithEnv(['PMSS_RUNTIME_LOCK_DIR' => $unsafe], function (): void {
                $this->assertThrowsRuntime(static function (): void {
                    \pmssRuntimeLockDir();
                }, 'Unsafe runtime lock directory');
            });
        }
        $this->assertSame('keep', file_get_contents($file));
        $this->assertSame($realDir, realpath($link));
        $this->pmssWithEnv(['PMSS_RUNTIME_LOCK_DIR' => $realDir], function () use ($realDir): void {
            $this->assertSame($realDir, \pmssRuntimeLockDir());
        });
    }

    public function testLockAcquireRejectsUnsafeModesBeforeFilesystemChanges(): void
    {
        $root = $this->pmssMakeTempDir('pmss-runtime-lock-modes-');
        $path = $this->pmssWriteFile($root.'/lock', 'retained lock state');
        $missing = $root.'/missing/lock';
        $owner = \pmssLockFileAcquire($path, true, 'c+');
        $this->assertTrue(is_resource($owner));

        try {
            // Both busy-handle policies must reject before opening or creating paths.
            foreach (['', 'w', 'w+', 'wb', 'wb+', 'w+b', 'wt', 'w+t', 'we', 'w+e', "w\0+", "c\0+", "\0"] as $mode) {
                foreach ([true, false] as $closeOnBusy) {
                    foreach ([$path, $root.'/new-lock', $missing] as $target) {
                        $this->pmssAssertNoPhpWarnings(function () use ($target, $mode, $closeOnBusy): void {
                            $busy = true;
                            $handle = \pmssLockFileAcquire($target, true, $mode, true, $closeOnBusy, $busy);
                            \pmssLockHandleRelease($handle);
                            $this->assertFalse($handle);
                            $this->assertFalse($busy, 'Rejected modes are not lock contention');
                        });
                    }
                    $this->assertSame('retained lock state', file_get_contents($path));
                    $this->assertFalse(file_exists($root.'/new-lock'));
                    $this->assertFalse(file_exists(dirname($missing)));
                }
            }

            $busy = null;
            $competing = \pmssLockFileAcquire($path, true, 'c+', false, true, $busy);
            \pmssLockHandleRelease($competing);
            $this->assertFalse($competing);
            $this->assertTrue($busy, 'Rejected opens must leave the owner lock held');
        } finally {
            \pmssLockHandleRelease($owner);
        }
    }

    public function testLockAcquirePreservesNonTruncatingModesAndBusyHandles(): void
    {
        $path = $this->pmssMakeTempFile('pmss-runtime-lock-modes-');
        foreach (['c', 'c+', 'cb', 'c+b', 'r', 'r+', 'rb', 'r+b', 'a', 'a+', 'ab', 'a+b'] as $mode) {
            $this->pmssWriteFile($path, 'retained lock state');
            $busy = true;
            $owner = \pmssLockFileAcquire($path, true, $mode, false, true, $busy);
            try {
                $this->assertTrue(is_resource($owner));
                $this->assertFalse($busy);
                // Legacy callers can retain an open, unlocked stream on contention.
                foreach ([true, false] as $closeOnBusy) {
                    $competing = \pmssLockFileAcquire($path, true, $mode, false, $closeOnBusy, $busy);
                    try {
                        $this->assertTrue($busy);
                        $this->assertSame(!$closeOnBusy, is_resource($competing));
                        $this->assertSame('retained lock state', file_get_contents($path));
                    } finally {
                        \pmssLockHandleRelease($competing, false);
                    }
                }
            } finally {
                \pmssLockHandleRelease($owner);
            }
        }
    }

    public function testLockAcquirePreservesNonTruncatingFileCreation(): void
    {
        $root = $this->pmssMakeTempDir('pmss-runtime-lock-create-');
        foreach (['c', 'c+', 'a', 'a+', 'x', 'x+', 'xb', 'x+b'] as $index => $mode) {
            $path = $root.'/'.$index.'/lock';
            $busy = true;
            $handle = \pmssLockFileAcquire($path, true, $mode, true, true, $busy);
            try {
                $this->assertTrue(is_resource($handle));
                $this->assertFalse($busy);
                $this->assertTrue(\pmssLockFileHandleMatchesPath($handle, $path));
                $this->assertSame('', file_get_contents($path));
                $this->assertSame(5, fwrite($handle, 'state'));
                $this->assertTrue(fflush($handle));
                $this->assertSame('state', file_get_contents($path));
            } finally {
                \pmssLockHandleRelease($handle);
            }
        }
    }

    public function testLockHandleOperationsRejectInvalidResourcesWithoutWarnings(): void
    {
        $path = $this->pmssMakeTempFile('pmss-runtime-lock-');
        $this->pmssWriteFile($path, 'unchanged');
        $invalid = \pmssTestingInvalidStreamValues($context, [null, false, true, 0, 'handle']);

        // A stream context is a live resource, but none of the file APIs accept it.
        foreach ($invalid as $handle) {
            $this->pmssAssertNoPhpWarnings(function () use ($handle, $path): void {
                $this->assertFalse(\pmssLockFileHandleMatchesPath($handle, $path));
                $this->assertSame([], \pmssLockHandleFdList($handle, dirname($path)));
                $this->assertFalse(\pmssLockHandleWritePid($handle));
                \pmssLockHandleRelease($handle);
                \pmssLockHandleRelease($handle, false);
            });
        }

        $this->assertSame('unchanged', file_get_contents($path));
        $this->assertTrue(is_resource($context), 'Rejected resources must remain untouched');
    }

    public function testLockHandleLifecyclePreservesPidAndReleaseBehavior(): void
    {
        $path = $this->pmssMakeTempFile('pmss-runtime-lock-');
        $lockDir = $this->pmssMakeTempDir('pmss-runtime-lock-dir-', 0700);
        // The cron lock name resolves under this test's own lock root, never the host's /run/pmss/locks.
        $this->pmssWithEnv(['PMSS_RUNTIME_LOCK_DIR' => $lockDir], function () use ($path, $lockDir): void {
        foreach ([[true, false], [false, false], [true, true], [false, true]] as [$unlock, $cron]) {
            $this->pmssWriteFile($path, str_repeat('old pid ', 8));
            $acquire = function (string $resolved) use ($path, $lockDir) {
                $this->assertSame($lockDir.'/pmss-test.lock', $resolved);
                return \pmssLockFileAcquire($path, true, 'c+');
            };
            $handle = $cron ? \pmssCronLockAcquire('test', null, $acquire) : \pmssLockFileAcquire($path, true, 'c+');
            $this->assertTrue(is_resource($handle));

            try {
                $this->assertTrue(\pmssLockFileHandleMatchesPath($handle, $path));
                stream_get_contents($handle); // Existing contents can leave the caller at EOF.
                $this->assertTrue(\pmssLockHandleWritePid($handle));
                $this->assertSame((string) getmypid(), file_get_contents($path));

                // A competing open must stay busy until the original handle closes.
                $busy = null;
                $competing = \pmssLockFileAcquire($path, true, 'c', false, true, $busy);
                \pmssLockHandleRelease($competing);
                $this->assertFalse($competing);
                $this->assertTrue($busy);
            } finally {
                \pmssLockHandleRelease($handle, $unlock);
            }

            $this->assertFalse(is_resource($handle));
            $reacquired = \pmssLockFileAcquire($path, true);
            try {
                $this->assertTrue(is_resource($reacquired), 'Release must allow the next lock acquisition');
            } finally {
                \pmssLockHandleRelease($reacquired);
            }
        }
        });
    }

    public function testCronLockSkipPreservesOutputAndExitPolicy(): void
    {
        foreach ([
            ['null', 0, '', "test already running; skipping\n"],
            ["'pmssCronLockSkipLog'", 0, 'TIMESTAMP: test already running; skipping', ''],
            ['static function (): void {}', 0, '', ''],
            ['static function ($message): void { echo "log:".$message; }', 0, 'log:test already running; skipping', ''],
            ['static function (): int { return 1; }', 1, '', ''],
        ] as [$callback, $rc, $stdout, $stderr]) {
            $code = 'require '.var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).'; '
                .'pmssCronLockAcquire("test", '.$callback.', static function ($path) { return false; }); exit(99);';
            ['result' => $result, 'stderrPath' => $stderrPath] = $this->pmssExecInlinePhpWithTempStderr($code);
            $this->assertSame($rc, $result['rc']);
            $this->assertSame($stdout, preg_replace('/\d{4}-\d\d-\d\d \d\d:\d\d:\d\d/', 'TIMESTAMP', $result['output']));
            $this->assertSame($stderr, file_get_contents($stderrPath));
        }
    }

    public function testLockHandleFdListPreservesMatchingSortedDescriptors(): void
    {
        $root = $this->pmssMakeTempDir('pmss-runtime-lock-fds-');
        $path = $this->pmssWriteFile($root.'/lock', '');
        $other = $this->pmssWriteFile($root.'/other', '');
        $fdRoot = $this->pmssEnsureDir($root.'/fds');
        foreach (['9' => $path, '3' => $path, '1' => $path, '4' => $other, 'name' => $path] as $fd => $target) {
            $this->pmssCreateSymlinkOrSkip($target, $fdRoot.'/'.$fd);
        }
        $handle = fopen($path, 'c+');

        try {
            $this->assertSame([3, 9], \pmssLockHandleFdList($handle, $fdRoot));
        } finally {
            \pmssLockHandleRelease($handle);
        }
    }

    public function testLockFileHandleMatchesCurrentPath(): void
    {
        $path = $this->pmssMakeTempFile('pmss-runtime-lock-');
        $handle = @fopen($path, 'c+');
        $this->assertTrue(is_resource($handle), 'Expected lock fixture handle');

        try {
            $this->assertTrue(\pmssLockFileHandleMatchesPath($handle, $path));
            $pathStat = lstat($path);
            $handleStat = null;
            $this->assertTrue(\pmssLockFileHandleMatchesPath($handle, $path, $pathStat, $handleStat));
            $this->assertSame([$pathStat['dev'], $pathStat['ino']], [$handleStat['dev'], $handleStat['ino']]);
        } finally {
            if (is_resource($handle)) {
                @fclose($handle);
            }
        }
    }

    public function testLockFileHandleRejectsReplacedPath(): void
    {
        $path = $this->pmssMakeTempFile('pmss-runtime-lock-');
        $handle = @fopen($path, 'c+');
        $this->assertTrue(is_resource($handle), 'Expected lock fixture handle');

        try {
            @unlink($path);
            $this->pmssWriteFile($path, "replacement\n");

            $this->assertFalse(\pmssLockFileHandleMatchesPath($handle, $path));
        } finally {
            if (is_resource($handle)) {
                @fclose($handle);
            }
        }
    }
}
