<?php
/** Verify borrowed log stream lifetime across metadata observations using memory streams. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';

class LogStreamLifetimeSafetyTest extends InputObservationTestCase
{
    public function testRetiredStreamsCannotCertifyMatchingOrMalformedMetadata(): void
    {
        $expected = [];
        foreach (['stream', 'path'] as $phase) {
            foreach (range(0, 4) as $unused) {
                $expected[] = [false, null, $phase === 'stream' ? ['stream'] : ['stream', 'path'], false];
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['stream', 'path'] as $retireAt) {
    foreach ([$valid, false, [], ['dev' => 7], ['dev' => 7, 'ino' => '19']] as $metadata) {
        $open = $file = $metadata;
        $handle = \pmssTestingMemoryStreamCreate();
        [$result, $caught] = pmssTestingOperationCapture(
            __NAMESPACE__.'\\pmssLogStreamIsFile', ['STDOUT', '/fixture/log']);
        $rows[] = [$result, $caught, $events, is_resource($handle)];
        $events = [];
    }
}
PHP)));
    }

    public function testMetadataFaultsKeepIdentityAfterRetiringTheBorrowedStream(): void
    {
        $this->assertSame([
            [null, true, ['stream'], false], [null, true, ['stream'], false],
            [null, true, ['stream', 'path'], false], [null, true, ['stream', 'path'], false],
        ], $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['stream', 'path'] as $retireAt) {
    foreach (caseKinds([$retireAt => 'metadata fault']) as $kind) {
        $open = $file = $valid;
        $handle = \pmssTestingMemoryStreamCreate();
        [$result, $caught] = pmssTestingOperationCapture(
            __NAMESPACE__.'\\pmssLogStreamIsFile', ['STDERR', '/fixture/log']);
        $rows[] = [$result, $caught === $faults[$retireAt], $events, is_resource($handle)];
    }
}
PHP)));
    }

    public function testLiveStreamsRetainIdentityPolicyAndCallerOwnership(): void
    {
        $expected = [];
        foreach ([true, false, false, false, false] as $result) {
            $expected[] = [$result, null, ['stream', 'path'], true];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
$retireAt = null;
foreach ([$valid, ['dev' => 8, 'ino' => 19], ['dev' => 7, 'ino' => 20],
    ['dev' => 7, 'ino' => 0], false] as $file) {
    $open = $valid;
    $handle = \pmssTestingMemoryStreamCreate();
    try {
        [$result, $caught] = pmssTestingOperationCapture(
            __NAMESPACE__.'\\pmssLogStreamIsFile', ['STDOUT', '/fixture/log']);
        $rows[] = [$result, $caught, $events, is_resource($handle)];
    } finally {
        \fclose($handle);
    }
    $events = [];
}
PHP)));
    }

    /** Intercept scripts/lib/log/append.php metadata without touching standard streams or host files. */
    private function fixture(): string
    {
        return $this->pmssObservationLibraryFixture('LogStreamLifetimeFixture', 'scripts/lib/log.php', <<<'PHP'
// Borrow a memory stream in place of the child's real console stream.
function constant($name) { return $GLOBALS['handle']; }
function fstat($handle) {
    return $GLOBALS['retireAt'] === 'stream'
        ? releaseThenObserve('stream', $handle, $GLOBALS['open']) : observe('stream', $GLOBALS['open']);
}
function stat($path) {
    return $GLOBALS['retireAt'] === 'path'
        ? releaseThenObserve('path', $GLOBALS['handle'], $GLOBALS['file']) : observe('path', $GLOBALS['file']);
}
warningsThrow();
$valid = ['dev' => 7, 'ino' => 19];
$events = $faults = [];
PHP, ['observe', 'releaseThenObserve', 'caseKinds', 'warningsThrow'], ['log/append.php']);
    }
}
