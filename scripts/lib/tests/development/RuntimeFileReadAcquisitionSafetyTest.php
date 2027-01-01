<?php
/** Verify reader/acquisition fault lifetimes together without host filesystem I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CaseRowsTestCase.php';
require_once __DIR__.'/../../testing/streamFixture.php';

class RuntimeFileReadAcquisitionSafetyTest extends CaseRowsTestCase
{
    public function testBoundaryFaultsClearMetadataAndReleaseOnlyAcquiredStreams(): void
    {
        $cases = $expected = [];
        $steps = ['cache', 'lstat', ['open', '/fixture/record', 'rbn'], 'fstat', 'read', 'close'];
        foreach ([null, 16] as $limit) {
            foreach (['cache', 'lstat', 'open', 'fstat', 'read', 'close'] as $index => $phase) {
                foreach (['RuntimeException', 'Error'] as $kind) {
                    $cases[] = [$limit, $phase, $kind];
                    $events = array_slice($steps, 0, $index + 1);
                    // Failures before acquisition own nothing; later faults must close exactly once.
                    if ($phase === 'fstat' || $phase === 'read') $events[] = 'close';
                    $expected[] = [null, null, true, $events, 0];
                }
            }
        }
        $this->assertSame($expected, $this->runCases($cases));
    }

    public function testCleanupFaultKeepsItsIdentityAcrossBothAcquisitionAndReadFailures(): void
    {
        $cases = $expected = [];
        foreach ([null, 16] as $limit) foreach (['fstat', 'read'] as $phase) {
            foreach (['RuntimeException', 'Error'] as $kind) foreach (['RuntimeException', 'Error'] as $closeKind) {
                $cases[] = [$limit, $phase, $kind, $closeKind];
                $events = ['cache', 'lstat', ['open', '/fixture/record', 'rbn'], 'fstat'];
                if ($phase === 'read') $events[] = 'read';
                $events[] = 'close';
                $expected[] = [null, null, true, $events, 0];
            }
        }
        // PHP finally precedence must survive the handoff from opener to reader.
        $this->assertSame($expected, $this->runCases($cases));
    }

    public function testNativeFailuresAndSuccessfulReadsKeepTheSameOwnershipContract(): void
    {
        $cases = $expected = [];
        foreach ([null, 16] as $limit) {
            foreach (['open-false', 'stat-false', 'inode', 'links', 'read-false', 'close-false', 'normal'] as $observation) {
                foreach (['', "raw\0bytes\n"] as $bytes) {
                    $cases[] = [$limit, null, null, null, $observation, $bytes];
                    $events = ['cache', 'lstat', ['open', '/fixture/record', 'rbn']];
                    if ($observation !== 'open-false') {
                        $events[] = 'fstat';
                        if (!in_array($observation, ['stat-false', 'inode', 'links'], true)) $events[] = 'read';
                        $events[] = 'close';
                    }
                    $accepted = $observation === 'normal';
                    $stat = ['mode' => 0100600, 'nlink' => 1, 'dev' => 7, 'ino' => 19, 'size' => strlen($bytes)];
                    $expected[] = [$accepted ? $bytes : null, $accepted ? $stat : null, true, $events, 0];
                }
            }
        }
        $this->assertSame($expected, $this->runCases($cases));
    }

    /** Native refusals in the opener and reader must preserve a later cleanup fault equally. */
    public function testRejectedInodesPreserveCloseFaultsWithoutReadingOrPublishingMetadata(): void
    {
        $cases = $expected = [];
        foreach ([null, 16] as $limit) foreach (['stat-false', 'inode', 'links'] as $observation) {
            foreach (['RuntimeException', 'Error'] as $close) foreach (['', "raw\0bytes\n"] as $bytes) {
                $cases[] = [$limit, null, null, $close, $observation, $bytes];
                $expected[] = [null, null, true,
                    ['cache', 'lstat', ['open', '/fixture/record', 'rbn'], 'fstat', 'close'], 0];
            }
        }
        $this->assertSame($expected, $this->runCases($cases));
    }

    public function testRetiredAcquisitionsAndReadsSkipClosureWithoutMaskingBoundaryFaults(): void
    {
        $cases = $expected = [];
        foreach ([null, 16] as $limit) foreach (['fstat', 'read'] as $phase) {
            foreach ([null, 'RuntimeException', 'Error'] as $kind) {
                foreach (['', "raw\0bytes\n"] as $bytes) foreach ([null, 'RuntimeException', 'Error'] as $pending) {
                    $cases[] = [$limit, $kind === null ? null : $phase, $kind, null, $phase.'-retired', $bytes, $pending];
                    $events = ['cache', 'lstat', ['open', '/fixture/record', 'rbn'], 'fstat'];
                    if ($phase === 'read') $events[] = 'read';
                    // Closed acquisition cannot reach reading; neither path may close a retired stream.
                    $expected[] = [null, null, true, $events, 0];
                }
            }
        }
        $this->assertSame($expected, $this->runCases($cases));
    }

    /** Keep the real reader, opener and inode matcher; intercept only native I/O boundaries. */
    private function runCases(array $cases): array
    {
        return $this->pmssRunCaseRowsFixture($this->pmssObservationFixture('RuntimeReadAcquisitionFixture',
            'scripts/lib/runtime/filesystem.php', <<<'PHP'
function clearstatcache($clear, $path) { observe('cache'); }
function lstat($path) { return observe('lstat', $GLOBALS['stat']); }
function fstat($handle) {
    if ($GLOBALS['observation'] === 'fstat-retired') \fclose($handle);
    observe('fstat');
    if ($GLOBALS['observation'] === 'stat-false') return false;
    $stat = $GLOBALS['stat'];
    if ($GLOBALS['observation'] === 'inode') ++$stat['ino'];
    if ($GLOBALS['observation'] === 'links') $stat['nlink'] = 2;
    return $stat;
}
function stream_get_contents($handle, $length = -1) {
    if ($GLOBALS['observation'] === 'read-retired') {
        $contents = \stream_get_contents($handle, $length);
        // Retire before either returning bytes or throwing the injected boundary fault.
        \fclose($handle);
        observe('read');
        return $contents;
    }
    observe('read');
    return $GLOBALS['observation'] === 'read-false' ? false : \stream_get_contents($handle, $length);
}
function fclose($handle) { return releaseThenObserve('close', $handle, $GLOBALS['observation'] !== 'close-false'); }
PHP
            .\pmssTestingMemoryStreamOpenSource('observe(["open", $path, $mode], null, "open"); if ($GLOBALS["observation"] === "open-false") return false;',
                '$GLOBALS["handles"][]', '$GLOBALS["bytes"]')
            , ['observe', 'releaseThenObserve'], ['filesystemStream.php', 'filesystemRead.php']), $cases, <<<'PHP'
    $case += [0 => null, 1 => null, 2 => null, 3 => null, 4 => 'normal', 5 => 'data', 6 => null];
    [$limit, $phase, $kind, $closeKind, $observation, $bytes, $pending] = $case;
    $stat = ['mode' => 0100600, 'nlink' => 1, 'dev' => 7, 'ino' => 19, 'size' => strlen($bytes)];
    $GLOBALS['events'] = $GLOBALS['handles'] = $GLOBALS['faults'] = [];
    // Retirement must bypass later reads and cleanup even when those boundaries would throw.
    $GLOBALS['faults'] = array_fill_keys($observation === 'fstat-retired' ? ['read', 'close'] : ['close'],
        $pending === null ? null : new $pending('pending retired-stream operation'));
    $expectedFault = null;
    if ($phase !== null) $GLOBALS['faults'][$phase] = $expectedFault = new $kind('boundary fault');
    if ($closeKind !== null) $GLOBALS['faults']['close'] = $expectedFault = new $closeKind('cleanup fault');
    $metadata = ['stale' => true];
    // Exercise the bounded public wrapper too; both paths must share acquisition and cleanup.
    $reader = __NAMESPACE__.'\\'.($limit === null ? 'pmssRegularFileRead' : 'pmssReadRegularFileContentsVerified');
    [$value, $caught, $live] = \pmssTestingStreamOperationCapture($reader, $GLOBALS['handles'],
        ['/fixture/record', null, $limit, &$metadata]);
    $rows[] = [$value, $metadata, $caught === $expectedFault, $GLOBALS['events'], $live];
PHP);
    }
}
