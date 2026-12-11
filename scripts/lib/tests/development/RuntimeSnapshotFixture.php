<?php
/** Build memory-only snapshot setup and callback capture for boundary fixtures. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/processFixture.php';

trait RuntimeSnapshotFixture
{
    /** Keep host-state stubs common while each caller owns its stream and fault boundaries. */
    private function snapshotFixtureSource(string $namespace, array $functions): string
    {
        return \PMSS\Testing\ProcessFixture\source($namespace, $functions)
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';'.<<<'PHP'
function posix_geteuid() { return 0; }
function umask($mask) { $previous = $GLOBALS['mask']; $GLOBALS['mask'] = $mask; return $previous; }
function pmssResolvePathFromEnv(...$args) { return '/fixture/snapshot.log'; }
function pmssPathSegmentsAreSafe(...$args) { return true; }
function pmssLockFilePathIsSafe(...$args) { return true; }
function pmssDirEnsureExists(...$args) { return true; }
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
PHP;
    }
}
