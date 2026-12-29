<?php
/** Guard benchmark reservation stream lifetimes without filesystem mutations or commands. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CaseRowsTestCase.php';
require_once __DIR__.'/../../testing/booleanFixture.php';

class StorageBenchmarkReservationLifetimeSafetyTest extends CaseRowsTestCase
{
    private const OPEN = ['open', '/fixture/reserved.dat', 'x'];
    private const CLOSES = [true, false, null, 0, 1, 0.0, 1.0, '', '1', 'true', [], [true]];

    /** Intercept scripts/lib/storageBenchmark/file.php acquisition and metadata with memory streams. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('BenchmarkReservationLifetimeFixture', 'scripts/lib/storageBenchmark/file.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';'.<<<'PHP'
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
        $this->assertSame([array_fill(0, 45, [null, true, [self::OPEN]]), true, 0],
            $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingJsonReportSource(<<<'PHP'
$values = \pmssTestingInvalidStreamValues($context, [null, false, true, 0, 1, -1, 0.0, 1.0, '', '1']);
$values[] = $text = \pmssTestingStringableValue('stream');
foreach ($values as $value)
foreach ([null, new \RuntimeException('pending metadata fault'), new \Error('pending metadata fault')] as $pending) {
    // Refused acquisition owns no stream, even when metadata inspection or closure would throw.
    $GLOBALS['faults'] = ['stat' => $pending, 'close' => $pending];
    $GLOBALS['openResult'] = $value;
    [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\storageBenchmarkFileReserve', ['/fixture/reserved.dat']);
    $rows[] = [$result, $caught === null, $events];
}
PHP, '[$rows, is_resource($context), $text->calls]')));
    }

    /** Retirement refuses even valid metadata and never replaces an observation fault with a stale close. */
    public function testMetadataRetirementRetainsFailureAndOriginalThrowables(): void
    {
        $this->assertSame(array_fill(0, 27, [null, true, [self::OPEN, 'stat'], false]),
            $this->pmssRunCaseRowsFixture($this->fixture().'$GLOBALS["retire"] = true;',
                [false, [], ['dev' => 7, 'ino' => 19]], <<<'PHP'
    $metadata = $case;
    foreach ([null, 'RuntimeException', 'Error'] as $type)
    foreach ([null, new \RuntimeException('pending close fault'), new \Error('pending close fault')] as $closeFault) {
        $failure = $type === null ? null : new $type('metadata fault');
        $GLOBALS['faults'] = ['stat' => $failure, 'close' => $closeFault];
        [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\storageBenchmarkFileReserve', ['/fixture/reserved.dat']);
        $rows[] = [$result, $caught === $failure, $events, is_resource($GLOBALS['handle'])];
    }
PHP));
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
        // Seven snapshots, twenty-one close results and both fault families at either observation.
        $this->assertSame([[array_fill(0, 1323, [true, true, [self::OPEN, 'stat', 'close'], false]), true], true, false, 0, 0, 0],
            $this->pmssRunTextContainerRowsFixture($this->fixture().'$closes = '.var_export(self::CLOSES, true).';', '1', <<<'PHP'
$identity = ['dev' => 7, 'ino' => 19];
$snapshots = [false, [], ['dev' => 7], ['ino' => 19], ['dev' => '7', 'ino' => 19], ['dev' => 7, 'ino' => 19.0], $identity];
foreach ($snapshots as $metadata) foreach (array_merge($closes, array_values($containers)) as $closed) {
    foreach ([null, new \RuntimeException('metadata fault'), new \Error('metadata fault')] as $statFault) {
        foreach ([null, new \RuntimeException('close fault'), new \Error('close fault')] as $closeFault) {
            $GLOBALS['metadata'] = $metadata;
            $GLOBALS['closeResult'] = $closed;
            $GLOBALS['faults'] = ['stat' => $statFault, 'close' => $closeFault];
            [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\storageBenchmarkFileReserve', ['/fixture/reserved.dat']);
            $expectedFault = $closeFault ?? $statFault;
            $expected = $expectedFault === null && $closed === true && $metadata === $identity ? $identity : null;
            $rows[] = [$result === $expected, $caught === $expectedFault, $events, is_resource($GLOBALS['handle'])];
        }
    }
}
PHP, ['$closes'], 'conversion fault', '[$rows, ftell($stream) === 0]'));
    }

    /** Zero, signed and extreme identities require native true closure without consuming return containers. */
    public function testLiveReservationsPreserveIdentityAndCloseResultPolicy(): void
    {
        $identities = [['dev' => 0, 'ino' => 0], ['dev' => 7, 'ino' => 19],
            ['dev' => PHP_INT_MIN, 'ino' => PHP_INT_MAX]];
        $closes = self::CLOSES;
        $expected = [];
        foreach ($identities as $identity) {
            foreach ($closes as $closed) {
                $expected[] = [$closed === true ? $identity : null, [self::OPEN, 'stat', 'close'], false];
            }
            // All nine malformed containers must refuse ownership without invoking conversions.
            array_push($expected, ...array_fill(0, 9, [null, [self::OPEN, 'stat', 'close'], false]));
        }
        $this->assertSame([[$expected, true], true, false, 0, 0, 0], $this->pmssRunTextContainerRowsFixture(
            $this->fixture().'$closes = '.var_export($closes, true).';$identities = '.var_export($identities, true).';', '1', <<<'PHP'
    foreach ($identities as $identity) foreach (array_merge($closes, array_values($containers)) as $closed) {
        $GLOBALS['metadata'] = $identity; $GLOBALS['closeResult'] = $closed;
        [$result, $events] = operationObserve(__NAMESPACE__.'\\storageBenchmarkFileReserve', ['/fixture/reserved.dat']);
        $rows[] = [$result, $events, is_resource($GLOBALS['handle'])];
    }
PHP, ['$identities', '$closes'], 'conversion fault', '[$rows, ftell($stream) === 0]'));
    }
}
