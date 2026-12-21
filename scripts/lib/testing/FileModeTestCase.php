<?php
/** Share permission guards and scoped mode changes for temporary test fixtures. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/../tests/common/TestCase.php';

abstract class FileModeTestCase extends TestCase
{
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
