<?php
/** Verify default scripts/lib/systemStatus/probes.php filesystem readers without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/TextContainerTestCase.php';
require_once __DIR__.'/../../systemStatus/probes.php';

final class SystemStatusDefaultReaderSafetyTest extends FunctionObservationTestCase
{
    /** Export the strict resolver beside intercepted reads and fixed host selectors. */
    private function fixtureScript(): string
    {
        return $this->pmssObservationFunctionsFixture('SystemStatusDefaultReaderFixture', ['pmssStatusContextResolve'],
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/systemStatus.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function pmssResolvePathFromEnv($key, $default) { return '/fixture/sources'; }
function getDistroCodename() { return 'bookworm'; }
function file_get_contents($path) { return observe(['readFile', $path], $GLOBALS['response'], 'read'); }
function readlink($path) { return observe(['readLink', $path], $GLOBALS['response'], 'read'); }
function runObserve($kind, $response, $path = '/fixture/value', $dependencies = []) {
    $GLOBALS['response'] = $response;
    $read = pmssStatusContextResolve($dependencies)[$kind];
    return operationObserve($read, [$path]);
}
warningsThrow();
PHP, ['observe', 'operationObserve', 'warningsThrow'], [], true);
    }

    public function testMalformedReadsCannotConvertObjectsOrConsumeStreams(): void
    {
        $this->assertSame([[[], 0], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson(
            $this->fixtureScript().TextContainerTestCase::pmssTextContainerSource('bookworm', <<<'PHP'
    $failures = [];
    foreach (array_merge([null, false, true, 0, 1, -1, 0.0, 1.0, INF, NAN], array_values($containers)) as $index => $response) {
        foreach (['readFile', 'readLink'] as $kind) {
            if (runObserve($kind, $response) !== ['', [[$kind, '/fixture/value']]]) $failures[] = [$kind, $index];
        }
    }
    return [$failures, ftell($stream)];
PHP)));
    }

    public function testTextKeepsExactBytesIncludingCallerValidatedCorruption(): void
    {
        // Report assembly owns NUL rejection; the reader must not trim or normalize its evidence.
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixtureScript().<<<'PHP'
$failures = [];
foreach (['', '0', 'bookworm', " \tbookworm\r\n", 'relative/target', "/fixture/quote'target", "\0bookworm\0"] as $response) {
    foreach (['readFile', 'readLink'] as $kind) {
        if (runObserve($kind, $response) !== [$response, [[$kind, '/fixture/value']]]) $failures[] = [$kind, $response];
    }
}
echo json_encode($failures);
PHP));
    }

    public function testUnusablePathsSkipBothNativeReaders(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixtureScript().<<<'PHP'
$failures = [];
$GLOBALS['faults']['read'] = new \Error('unexpected read');
$paths = array_merge([''], iterator_to_array(\pmssTestingNulInsertions('/fixture/value')));
foreach ($paths as $path) {
    foreach (['readFile', 'readLink'] as $kind) {
        if (runObserve($kind, 'bookworm', $path) !== ['', []]) $failures[] = [$kind, $path];
    }
}
echo json_encode($failures);
PHP));
    }

    public function testUsableSelectorsKeepExactBytesAndSingleRead(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixtureScript().<<<'PHP'
$failures = [];
foreach (['/fixture/value', 'relative/value', '/', '0', ' ', " /fixture/value\n", "/fixture/quote'value"] as $path) {
    foreach (['readFile', 'readLink'] as $kind) {
        if (runObserve($kind, 'bookworm', $path) !== ['bookworm', [[$kind, $path]]]) $failures[] = [$kind, $path];
    }
}
echo json_encode($failures);
PHP));
    }

    public function testReadFaultsKeepTheirOriginalIdentity(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixtureScript().<<<'PHP'
$failures = [];
foreach ([\RuntimeException::class, \Error::class] as $class) {
    foreach (['readFile', 'readLink'] as $kind) {
        $fault = $GLOBALS['faults']['read'] = new $class('read fault');
        [$result, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\runObserve', [$kind, 'bookworm']);
        if ($result !== null || $caught !== $fault || $GLOBALS['events'] !== [[$kind, '/fixture/value']]) {
            $failures[] = [$class, $kind];
        }
    }
}
echo json_encode($failures);
PHP));
    }

    public function testInjectedReadersRetainTheirOwnInputAndOutputPolicy(): void
    {
        // Overrides bypass native reads and remain responsible for their selectors and result types.
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixtureScript().<<<'PHP'
$failures = [];
$GLOBALS['faults']['read'] = new \Error('unexpected native read');
foreach (['readFile', 'readLink'] as $kind) {
    $value = new \stdClass();
    $read = static function ($path) use ($value) { return observe(['override', $path], $value, 'override'); };
    foreach (['', "/fixture/\0value", '/fixture/value'] as $path) {
        if (runObserve($kind, 'ignored', $path, [$kind => $read]) !== [$value, [['override', $path]]]) $failures[] = $kind;
    }
    if (pmssStatusContextResolve([$kind => $read])[$kind] !== $read) $failures[] = $kind;
}
echo json_encode($failures);
PHP));
    }
}
