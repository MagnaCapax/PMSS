<?php
/** Guard benchmark reservation stream lifetimes without filesystem mutations or commands. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/outputFixture.php';

class StorageBenchmarkReservationLifetimeSafetyTest extends InputObservationTestCase
{
    private const OPEN = ['open', '/fixture/reserved.dat', 'x'];

    /** Intercept scripts/lib/storageBenchmark/file.php acquisition and metadata with memory streams. */
    private function fixture(): string
    {
        return $this->pmssObservationFixture('BenchmarkReservationLifetimeFixture', 'scripts/lib/storageBenchmark/file.php',
            'require_once '
            .var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';require_once '
            .var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function fopen($path, $mode) {
    observe(['open', $path, $mode], null, 'open');
    return $GLOBALS['handle'] = $GLOBALS['openResult'] === 'stream'
        ? \pmssTestingMemoryStreamCreate() : $GLOBALS['openResult'];
}
function fstat($handle) {
    if ($GLOBALS['retire']) \fclose($handle);
    return observe('stat', $GLOBALS['metadata']);
}
function fclose($handle) {
    \fclose($handle);
    return observe('close', $GLOBALS['closeResult']);
}
$GLOBALS['openResult'] = 'stream';
$GLOBALS['retire'] = false;
$GLOBALS['metadata'] = ['dev' => 7, 'ino' => 19];
$GLOBALS['closeResult'] = true;
PHP
            , ['observe', 'operationObserve', 'operationCaptureObserve', 'caseKinds']);
    }

    public function testMalformedOpensCannotReachMetadataOrClosure(): void
    {
        $this->assertSame([array_fill(0, 15, [null, true, [self::OPEN]]), true, 0],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$values = \pmssTestingInvalidStreamValues($context, [null, false, true, 0, 1, -1, 0.0, 1.0, '', '1']);
$values[] = $text = \pmssTestingStringableValue('stream');
$rows = [];
foreach ($values as $value) {
    $GLOBALS['openResult'] = $value;
    [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\storageBenchmarkFileReserve', ['/fixture/reserved.dat']);
    $rows[] = [$result, $caught === null, $events];
}
echo json_encode([$rows, is_resource($context), $text->calls]);
PHP));
    }

    /** Retirement refuses even valid metadata and never replaces an observation fault with a stale close. */
    public function testMetadataRetirementRetainsFailureAndOriginalThrowables(): void
    {
        $this->assertSame(array_fill(0, 9, [null, true, [self::OPEN, 'stat'], false]),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$GLOBALS['retire'] = true;
PHP
            ."\n".FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([false, [], ['dev' => 7, 'ino' => 19]] as $metadata) {
    $GLOBALS['metadata'] = $metadata;
    foreach ([null, 'RuntimeException', 'Error'] as $type) {
        $failure = $type === null ? null : new $type('metadata fault');
        $GLOBALS['faults'] = ['stat' => $failure];
        [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\storageBenchmarkFileReserve', ['/fixture/reserved.dat']);
        $rows[] = [$result, $caught === $failure, $events, is_resource($GLOBALS['handle'])];
    }
}
PHP)));
    }

    public function testLiveMetadataFaultsStillCloseBeforePropagation(): void
    {
        $this->assertSame(array_fill(0, 2, [null, true, [self::OPEN, 'stat', 'close'], false]),
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (caseKinds(['stat' => 'metadata fault']) as $type) {
    [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\storageBenchmarkFileReserve', ['/fixture/reserved.dat']);
    $rows[] = [$result, $caught === $GLOBALS['faults']['stat'], $events, is_resource($GLOBALS['handle'])];
}
PHP)));
    }

    /** Failed acquisition owns no stream and must preserve the original failure without later I/O. */
    public function testOpenFaultsCannotReachMetadataOrClosure(): void
    {
        $this->assertSame(array_fill(0, 2, [null, true, [self::OPEN], null]),
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (caseKinds(['open' => 'acquisition fault']) as $type) {
    $GLOBALS['handle'] = null;
    [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\storageBenchmarkFileReserve', ['/fixture/reserved.dat']);
    $rows[] = [$result, $caught === $GLOBALS['faults']['open'], $events, $GLOBALS['handle']];
}
PHP)));
    }

    /** Cleanup faults take finally precedence; unsuccessful closure cannot hide an earlier metadata fault. */
    public function testCompetingMetadataAndCloseFaultsPreservePrecedenceAndRelease(): void
    {
        $this->assertSame(array_fill(0, 54, [true, true, [self::OPEN, 'stat', 'close'], false]),
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
$identity = ['dev' => 7, 'ino' => 19];
foreach ([false, [], $identity] as $metadata) foreach ([false, true] as $closed) {
    foreach ([null, new \RuntimeException('metadata fault'), new \Error('metadata fault')] as $statFault) {
        foreach ([null, new \RuntimeException('close fault'), new \Error('close fault')] as $closeFault) {
            $GLOBALS['metadata'] = $metadata; $GLOBALS['closeResult'] = $closed;
            $GLOBALS['faults'] = ['stat' => $statFault, 'close' => $closeFault];
            [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\storageBenchmarkFileReserve', ['/fixture/reserved.dat']);
            $expectedFault = $closeFault ?? $statFault;
            $expected = $expectedFault === null && $closed && $metadata === $identity ? $identity : null;
            $rows[] = [$result === $expected, $caught === $expectedFault, $events, is_resource($GLOBALS['handle'])];
        }
    }
}
PHP)));
    }

    /** Zero, signed and extreme native identities retain their bytes and native close-success requirement. */
    public function testLiveReservationsPreserveIdentityAndCloseResultPolicy(): void
    {
        $identities = [['dev' => 0, 'ino' => 0], ['dev' => 7, 'ino' => 19],
            ['dev' => PHP_INT_MIN, 'ino' => PHP_INT_MAX]];
        $expected = [];
        foreach ($identities as $identity) foreach ([true, false] as $closed) {
            $expected[] = [$closed ? $identity : null, [self::OPEN, 'stat', 'close'], false];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture()
            .\pmssTestingCaseRowsSource($identities, <<<'PHP'
foreach ([true, false] as $closed) {
    $GLOBALS['metadata'] = $case; $GLOBALS['closeResult'] = $closed;
    [$result, $events] = operationObserve(__NAMESPACE__.'\\storageBenchmarkFileReserve', ['/fixture/reserved.dat']);
    $rows[] = [$result, $events, is_resource($GLOBALS['handle'])];
}
PHP)));
    }
}
