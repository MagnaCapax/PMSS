<?php
/** Share permission guards, scoped mode changes and repeat-write checks for temporary fixtures. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/../tests/common/TestCase.php';

abstract class FileModeTestCase extends TestCase
{
    /** Exercise missing, linked and custom targets in order; expected bytes and the mutation stay caller-owned. */
    protected function pmssAssertFileMutationGuards(string $path, string $outside, string $original,
        string $custom, callable $operation): void
    {
        $operation();
        $this->assertFalse(file_exists($path));
        $this->pmssWriteFile($outside, $original);
        symlink($outside, $path);
        $operation();
        $this->assertTrue(is_link($path));
        $this->assertSame($original, file_get_contents($outside));
        unlink($path);
        $this->pmssWriteFile($path, $custom);
        $operation();
        $this->assertSame($custom, file_get_contents($path));
    }

    /** Observe an existing fixture around a repeat operation; callers retain the expected bytes and optional mode. */
    protected function pmssAssertFileUnchanged(string $path, string $expected, callable $operation,
        ?int $mode = null, string $message = ''): void
    {
        clearstatcache(true, $path);
        $metadata = stat($path);
        if ($mode !== null) $this->assertSame($mode, $metadata['mode'] & 0777, $message);
        $operation();
        clearstatcache(true, $path);
        $this->assertSame($expected, file_get_contents($path), $message);
        $this->assertSame($metadata['ino'], stat($path)['ino'], $message);
    }

    /** File modes only bind accounts other than uid 0; keep permission-refusal cases skipped for root. */
    protected function pmssRequireModesToBind(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            throw new SkipTest('file modes do not restrict uid 0; run as an unprivileged user');
        }
    }

    /** Change only a caller-owned fixture path, restoring its explicit mode even when assertions throw. */
    protected function pmssWithFileMode(string $path, int $mode, int $restoreMode, callable $operation): void
    {
        chmod($path, $mode);
        try { $operation(); }
        finally { chmod($path, $restoreMode); }
    }
}
