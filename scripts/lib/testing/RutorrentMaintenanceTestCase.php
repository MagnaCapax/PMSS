<?php
/** Share temporary ruTorrent account files, guarded delivery and repeat-maintenance checks. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/FileModeTestCase.php';
require_once __DIR__.'/../update/users.php';

abstract class RutorrentMaintenanceTestCase extends FileModeTestCase
{
    /** Track the whole synthetic home; callers retain source bytes and any explicit initial mode. */
    protected function pmssRutorrentFileFixture(string $prefix, string $relative, ?string $content = null,
        ?int $mode = null): array
    {
        $home = $this->pmssMakeTrackedUserHomeTree($prefix, 'fixtur01', dirname($relative));
        $path = $this->pmssWriteRelativeFile($home, $relative, $content ?? $this->pmssReadRepoFile('etc/skel/'.$relative));
        if ($mode !== null) chmod($path, $mode);
        return [$home, $path];
    }

    /** Retain the existing byte, inode and optional permission checks around the second maintenance pass. */
    protected function pmssAssertRutorrentFileUnchanged(string $home, string $path, string $expected,
        ?int $mode = null, string $message = ''): void
    {
        $this->pmssAssertFileUnchanged($path, $expected, function () use ($home): void {
            \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        }, $mode, $message);
    }

    /** Missing, symlinked and customized files exercise the same production writer in their original order. */
    protected function pmssAssertRutorrentFileMutationGuards(string $prefix, string $relative,
        string $original, string $custom): void
    {
        $home = $this->pmssMakeTrackedUserHomeTree($prefix.'safe-', 'fixtur01', dirname($relative));
        $this->pmssAssertFileMutationGuards($home.'/'.$relative,
            $this->pmssMakeTempDir($prefix.'outside-').'/'.basename($relative), $original, $custom,
            function () use ($home): void {
                \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
            });
    }

    /** Return the first maintained script after verifying repeat stability; expected bytes remain caller-owned. */
    protected function pmssRutorrentMaintainedScript(string $prefix, string $relative, ?string $source = null,
        ?string $expected = null): string
    {
        [$home, $path] = $this->pmssRutorrentFileFixture($prefix, $relative, $source, 0640);
        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        $first = file_get_contents($path);
        if ($expected !== null) $this->assertSame($expected, $first);
        $this->pmssAssertRutorrentFileUnchanged($home, $path, $expected ?? $first, 0640);
        return $first;
    }
}
