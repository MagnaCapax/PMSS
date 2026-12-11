<?php
/** Verify borrowed-stream lifetimes in scripts/lib/runtime/filesystem.php's inode matcher. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../runtime.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RuntimeFileIdentityLifetimeSafetyTest extends TestCase
{
    public function testRetiredStreamsStopBeforeLaterProbesAndMetadataPublication(): void
    {
        $script = <<<'PHP'
$rows = [];
foreach ([[false, 'safe'], [false, 'fstat'], [false, 'stat'], [true, 'fstat']] as [$supplied, $phase]) {
    $GLOBALS['retireAt'] = $phase;
    $rows[] = check($supplied);
}
echo json_encode($rows);
PHP;
        $this->assertSame([
            [false, null, true, ['safe'], false],
            [false, null, true, ['safe', 'fstat'], false],
            [false, null, true, ['safe', 'fstat', 'stat'], false],
            [false, null, true, ['fstat'], false],
        ], $this->observe($script));
    }

    public function testProbeFaultsRetainIdentityAndCallerOwnedSurvivors(): void
    {
        $script = <<<'PHP'
$rows = [];
foreach ([\RuntimeException::class, \Error::class] as $kind) {
    foreach ([[false, 'safe'], [false, 'fstat'], [false, 'stat'], [true, 'fstat']] as [$supplied, $phase]) {
        foreach ([null, $phase] as $retireAt) {
            $GLOBALS['retireAt'] = $retireAt;
            $GLOBALS['failure'] = new $kind('probe failure');
            $GLOBALS['faults'] = [$phase => $GLOBALS['failure']];
            $rows[] = check($supplied);
        }
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ([0, 1] as $kind) {
            foreach ([['safe'], ['safe', 'fstat'], ['safe', 'fstat', 'stat'], ['fstat']] as $events) {
                foreach ([true, false] as $live) $expected[] = [null, null, true, $events, $live];
            }
        }
        $this->assertSame($expected, $this->observe($script));
    }

    public function testLiveStreamsKeepMatchingMetadataAndSuppliedSnapshotPolicy(): void
    {
        $script = <<<'PHP'
$rows = [];
foreach ([false, true] as $supplied) {
    foreach ([[['dev' => 7, 'ino' => 19], ['dev' => 7, 'ino' => 19]],
        [['dev' => 7, 'ino' => 19], ['dev' => 7, 'ino' => 20]],
        [false, ['dev' => 7, 'ino' => 19]], [[], []],
        [['dev' => PHP_INT_MIN, 'ino' => PHP_INT_MAX], ['dev' => PHP_INT_MIN, 'ino' => PHP_INT_MAX]]]
        as [$opened, $named]) {
        $GLOBALS['opened'] = $opened; $GLOBALS['named'] = $named;
        $rows[] = check($supplied);
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ([false, true] as $supplied) {
            foreach ([[true, ['dev' => 7, 'ino' => 19]], [false, ['dev' => 7, 'ino' => 19]],
                [false, null], [$supplied, []], [true, ['dev' => PHP_INT_MIN, 'ino' => PHP_INT_MAX]]]
                as [$match, $metadata]) {
                $expected[] = [$match, $metadata, true, $supplied ? ['fstat'] : ['safe', 'fstat', 'stat'], true];
            }
        }
        $this->assertSame($expected, $this->observe($script));
    }

    /** Intercept path probes; native memory-stream operations expose stale-handle use. */
    private function observe(string $script): array
    {
        $fixture = \PMSS\Testing\ProcessFixture\source('FileIdentityLifetimeFixture', ['observe']).<<<'PHP'
$GLOBALS['opened'] = $GLOBALS['named'] = ['dev' => 7, 'ino' => 19];
function probe($phase, $result) {
    if (($GLOBALS['retireAt'] ?? null) === $phase) \fclose($GLOBALS['stream']);
    return observe($phase, $result);
}
function pmssLockFilePathIsSafe($path) { return probe('safe', true); }
function fstat($handle) { \fstat($handle); return probe('fstat', $GLOBALS['opened']); }
function stat($path) { return probe('stat', $GLOBALS['named']); }
function check($supplied) {
    $GLOBALS['events'] = [];
    $stream = $GLOBALS['stream'] = \pmssTestingMemoryStreamCreate('state');
    $metadata = ['stale' => true];
    try {
        [$result, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\pmssLockFileHandleMatchesPath',
            [$stream, '/fixture/state', $supplied ? $GLOBALS['named'] : null, &$metadata]);
        return [$result, $metadata, $caught === ($GLOBALS['failure'] ?? null),
            $GLOBALS['events'], is_resource($stream)];
    } finally {
        // The helper borrows its stream; only this fixture closes surviving handles.
        if (is_resource($stream)) \fclose($stream);
    }
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        $fixture .= \pmssTestingFunctionExports(['pmssStreamHandleIsOpen', 'pmssFilesystemStatSameInode',
            'pmssLockFileHandleMatchesPath'], 'FileIdentityLifetimeFixture');
        return $this->pmssRunInlinePhpJson($fixture.$script);
    }
}
