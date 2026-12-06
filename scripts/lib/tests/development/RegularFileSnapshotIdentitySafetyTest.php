<?php
/** Verify native identity evidence before regular-file acquisition in both filesystem copies. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once __DIR__.'/../../testing/inputFixture.php';

class RegularFileSnapshotIdentitySafetyTest extends TestCase
{
    public function testMalformedSnapshotsCannotAuthorizeAnOpenEvenWhenHandleMetadataWouldMatch(): void
    {
        $snapshot = ['mode' => 0100644, 'dev' => 1, 'ino' => 2];
        $snapshots = [];
        // A matching missing/null pair is not evidence that the path identifies an inode.
        // Mutate one required field while the remaining stat record stays usable.
        foreach (['mode', 'dev', 'ino'] as $field) {
            $missing = $snapshot;
            unset($missing[$field]);
            $snapshots[] = $missing;
            foreach (\pmssTestingFieldMutations($snapshot, [$field],
                [null, false, true, 0.0, 1.0, 1.5, INF, NAN, '1', '33188', '', [], [1], new \stdClass()]) as [, $invalid]) $snapshots[] = $invalid;
        }
        foreach (['pmss', 'pmssSupportLocal'] as $prefix) {
            $results = $this->observeSnapshots($prefix, $snapshots);
            // Rejection clears stale metadata without reaching fopen or fstat.
            $expected = [];
            foreach ($snapshots as $ignored) {
                $expected[] = [true, false, null, ['cache', 'lstat']];
                $expected[] = [true, false, null, []];
            }
            $this->assertSame($expected, $results, $prefix.' malformed snapshots');
        }
    }

    public function testNativeIdentityExtremesKeepMetadataAndCallerOwnedStreams(): void
    {
        $snapshots = [];
        // Preserve the matcher's existing integer range, including zero and signed identities.
        foreach ([0, 1, PHP_INT_MAX, PHP_INT_MIN] as $dev) {
            foreach ([0, 2, PHP_INT_MAX, PHP_INT_MIN] as $ino) {
                // Extension fields stay opaque and transfer unchanged on success.
                $snapshots[] = ['mode' => 0100600, 'dev' => $dev, 'ino' => $ino,
                    'extension' => ['ignored' => true]];
            }
        }
        foreach (['pmss', 'pmssSupportLocal'] as $prefix) {
            $expected = [];
            foreach ($snapshots as $snapshot) {
                foreach ([['cache', 'lstat'], []] as $events) {
                    $expected[] = [false, true, $snapshot, array_merge($events, [['open', '/fixture/state', 'rbn'], 'fstat'])];
                }
            }
            $this->assertSame($expected, $this->observeSnapshots($prefix, $snapshots), $prefix.' native snapshots');
        }
    }

    /** Intercept only observation boundaries; the real inode matcher runs on memory streams. */
    private function observeSnapshots(string $prefix, array $snapshots): array
    {
        $namespace = 'RegularFileSnapshotIdentityFixture';
        $script = \PMSS\Testing\ProcessFixture\source($namespace, ['observe']).<<<'PHP'
use function pmssTestingMemoryStreamCreate, pmssTestingStreamLeaksClose;
function clearstatcache($clear, $path) { observe('cache'); }
function lstat($path) { return observe('lstat', $GLOBALS['snapshot']); }
function fopen($path, $mode) {
    observe(['open', $path, $mode]);
    return $GLOBALS['handle'] = pmssTestingMemoryStreamCreate();
}
function fstat($handle) { return observe('fstat', $GLOBALS['snapshot']); }
PHP;
        // Keep the real matcher so identical malformed observations expose the original gap.
        $script .= $prefix === 'pmss'
            ? $this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/filesystem.php', $namespace, ['filesystemStream.php'])
            : $this->pmssInlinePhpLibraryInNamespace('etc/skel/bin/pmssSupport/localFilesystem.php', $namespace);
        $script .= '$snapshots = '.var_export($snapshots, true).';'.str_replace('__OPENER__', $prefix.'RegularFileOpenVerified', <<<'PHP'
$results = [];
foreach ($snapshots as $snapshot) {
    $GLOBALS['snapshot'] = $snapshot;
    // Cover both observed and explicitly supplied snapshots with the same evidence.
    foreach ([false, true] as $supplied) {
        $GLOBALS['events'] = []; $GLOBALS['handle'] = null;
        $metadata = ['stale' => true];
        try {
            $result = __OPENER__('/fixture/state', $supplied ? $snapshot : null, $metadata);
            $results[] = [$result === false, is_resource($result) && $result === $GLOBALS['handle'],
                $metadata, $GLOBALS['events']];
        } finally {
            // Successful acquisition transfers ownership; only the fixture closes its stream.
            pmssTestingStreamLeaksClose([$GLOBALS['handle']]);
        }
    }
}
echo json_encode($results);
PHP
        );
        return $this->pmssRunInlinePhpJson($script);
    }
}
