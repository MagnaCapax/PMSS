<?php
/** Verify restart audit completion and cleanup using memory streams without account operations. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RestartUserLogCloseSafetyTest extends TestCase
{
    /** Lock refusal skips output; flush refusal cannot certify a completed audit record. */
    public function testMalformedLockAndFlushResultsCannotReportSuccess(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['lock', 'flush'] as $phase) {
    foreach ([false, null, 0, 1, -1, 0.0, 1.0, INF, -INF, NAN, '', '1', 'true', [], [true], new \stdClass()] as $status) {
        foreach ([false, true] as $created) {
            [$result, $identity, $live, $events, $payloads] = auditObserve(true, $created, '', true, [$phase => $status]);
            $rows[] = [$result, $identity, $live, array_slice($events, $created ? 4 : 2), count($payloads)];
        }
    }
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_merge(
            array_fill(0, 32, [false, true, false, ['lock', 'close'], 0]),
            array_fill(0, 32, [false, true, false, ['lock', 'write', 'flush', 'close'], 1])
        ), $this->pmssRunInlinePhpJson($script));
    }

    /** Truthy substitutes for a native close result cannot certify audit completion. */
    public function testMalformedCloseResultsCannotReportSuccess(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([false, null, 0, 1, 0.0, 1.0, '', '1', 'true', [], [true], new \stdClass()] as $closed) {
    foreach ([false, true] as $created) $rows[] = auditObserve($closed, $created);
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 24, [false, true, false, ['lock', 'write', 'flush', 'close'],
            ["{\"user\":\"fixtur01\",\"outcome\":\"success\"}\n"]]), array_map(static function ($row) {
                [$result, $identity, $live, $events, $payloads] = $row;
                return [$result, $identity, $live, array_slice($events, -4), $payloads];
            }, $this->pmssRunInlinePhpJson($script)));
    }

    /** Successful existing/new logs retain exact JSON bytes and the creation-only permission work. */
    public function testNativeSuccessPreservesPayloadAndOperationOrder(): void
    {
        $script = $this->fixture().<<<'PHP'
echo json_encode([auditObserve(true, false), auditObserve(true, true)]);
PHP;
        $payloads = ["{\"user\":\"fixtur01\",\"outcome\":\"success\"}\n"];
        $this->assertSame([
            [true, true, false, ['open', 'stat', 'lock', 'write', 'flush', 'close'], $payloads],
            [true, true, false, ['open', 'stat', 'chmod', 'chgrp', 'lock', 'write', 'flush', 'close'], $payloads],
        ], $this->pmssRunInlinePhpJson($script));
    }

    /** Earlier refusals still close once; lock/short-write failures skip later output stages. */
    public function testEarlierFailuresRemainFailuresRegardlessOfCloseResult(): void
    {
        $phases = ['stat', 'chmod', 'chgrp', 'lock', 'write', 'flush'];
        $script = $this->fixture().'$phases = '.var_export($phases, true).';'.<<<'PHP'
$rows = [];
foreach ($phases as $phase) {
    foreach ([false, true] as $closed) $rows[] = auditObserve($closed, true, $phase);
}
echo json_encode($rows);
PHP;
        $prefix = ['open'];
        $expected = [];
        foreach ($phases as $phase) {
            $prefix[] = $phase;
            foreach ([false, true] as $closed) $expected[] = [false, true, false, array_merge($prefix, ['close'])];
        }
        $this->assertSame($expected,
            array_map(static function ($row) { return array_slice($row, 0, 4); }, $this->pmssRunInlinePhpJson($script)));
    }

    /** Original throwables propagate; close throwables retain PHP's normal finally precedence. */
    public function testFaultsPreserveCleanupAndThrowableIdentity(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['stat', 'chmod', 'chgrp', 'lock', 'write', 'flush', 'close'] as $phase) {
    foreach ([[$phase], [$phase, 'close']] as $faults) {
        foreach (caseKinds($faults) as $kind) {
            $rows[] = auditObserve(true, true, '', false);
        }
    }
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 28, [null, true, false, 'close']), array_map(static function ($row) {
            [$result, $identity, $live, $events] = $row;
            return [$result, $identity, $live, end($events)];
        }, $this->pmssRunInlinePhpJson($script)));
    }

    /** Intercept scripts/lib/user/restartLog.php; native close releases only fixture-owned memory. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('RestartAuditCloseFixture',
            ['caseStart', 'caseKinds', 'observe', 'operationTrace']).<<<'PHP'
function pmssPathSegmentsAreSafe($path, $missing) { return true; }
function is_link($path) { return false; }
function is_dir($path) { return true; }
function is_file($path) { return true; }
function file_exists($path) { return !$GLOBALS['created']; }
function pmssFileOpenWithUmask($path, $mode, $mask) {
    observe('open'); return $GLOBALS['handles'][] = \pmssTestingMemoryStreamCreate();
}
function clearstatcache($real, $path) {}
function fstat($handle) { return observe('stat', $GLOBALS['falseAt'] === 'stat' ? false : metadata()); }
function lstat($path) { return metadata(); }
function metadata() { return ['mode' => 0100640, 'dev' => 1, 'ino' => 2]; }
function chmod($path, $mode) { return observe('chmod', $GLOBALS['falseAt'] !== 'chmod'); }
function chgrp($path, $group) { return observe('chgrp', $GLOBALS['falseAt'] !== 'chgrp'); }
function flock($handle, $mode) {
    return observe('lock', array_key_exists('lock', $GLOBALS['statuses']) ? $GLOBALS['statuses']['lock'] : $GLOBALS['falseAt'] !== 'lock');
}
function fwrite($handle, $bytes) {
    $GLOBALS['payloads'][] = $bytes;
    return observe('write', strlen($bytes) - ($GLOBALS['falseAt'] === 'write' ? 1 : 0));
}
function fflush($handle) {
    return observe('flush', array_key_exists('flush', $GLOBALS['statuses']) ? $GLOBALS['statuses']['flush'] : $GLOBALS['falseAt'] !== 'flush');
}
function fclose($handle) { \fclose($handle); return observe('close', $GLOBALS['closed']); }
function auditObserve($closed, $created, $falseAt = '', $reset = true, array $statuses = []) {
    if ($reset) caseStart([], null);
    $GLOBALS['closed'] = $closed; $GLOBALS['created'] = $created;
    $GLOBALS['falseAt'] = $falseAt; $GLOBALS['payloads'] = [];
    $GLOBALS['statuses'] = $statuses;
    return array_merge(operationTrace(__NAMESPACE__.'\\pmssRestartUserLogWrite',
        [['user' => 'fixtur01', 'outcome' => 'success'], '/fixture/restart.log']), [$GLOBALS['payloads']]);
}
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/restartLog.php', 'RestartAuditCloseFixture');
    }
}
