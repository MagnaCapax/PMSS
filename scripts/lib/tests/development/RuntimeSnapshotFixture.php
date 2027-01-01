<?php
/** Assemble memory-only snapshot boundaries with shared setup, warning promotion and library loading. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/InputObservationTestCase.php';

trait RuntimeSnapshotFixture
{
    /** Share host-state stubs and fault factories while callers retain stream and fault boundaries. */
    private function snapshotFixtureSource(string $namespace, array $functions, string $shims): string
    {
        return $this->pmssObservationFixture($namespace, 'scripts/lib/runtime/snapshot.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/processFailureFixture.php'), true).';'.<<<'PHP'
function posix_geteuid() { return 0; }
function umask($mask) { $previous = $GLOBALS['mask']; $GLOBALS['mask'] = $mask; return $previous; }
function pmssResolvePathFromEnv(...$args) { return '/fixture/snapshot.log'; }
function pmssPathSegmentsAreSafe(...$args) { return true; }
function pmssLockFilePathIsSafe(...$args) { return true; }
function pmssDirEnsureExists(...$args) { return true; }
// Capture bytes and retire natively before the caller records or faults its close boundary.
function retire($handle) {
    \rewind($handle); $GLOBALS['bytes'] = \stream_get_contents($handle); \fclose($handle);
}
// Stay in the child namespace so callback closure still reaches the caller's intercepted fclose.
function snapshotCapture($status, $closeEarly, string $bytes, $failure = null) {
    [$result, $caught, $live] = \pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssRunSnapshotLogTask', $GLOBALS['handles'],
        ['snapshot-test.php', 'PMSS_TEST_SNAPSHOT_UNUSED', '/fixture/snapshot.log', static function ($handle) use ($status, $closeEarly, $bytes) {
            observe('callback'); \fwrite($handle, $bytes);
            if ($closeEarly) fclose($handle);
            return $status;
        }]);
    // Observe leaks before native fixture cleanup and retain exact injected-fault identity.
    return [$result, $caught === $failure, $live, $GLOBALS['mask'], $GLOBALS['events'], $GLOBALS['bytes']];
}
PHP
            .$shims, $functions);
    }
}
