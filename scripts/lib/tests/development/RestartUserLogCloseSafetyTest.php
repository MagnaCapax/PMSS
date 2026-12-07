<?php
/** Verify restart audit completion and cleanup using memory streams without account operations. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RestartUserLogCloseSafetyTest extends TestCase
{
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
        foreach ($this->pmssRunInlinePhpJson($script) as [$result, $identity, $live, $events, $payloads]) {
            $this->assertSame([false, true, false], [$result, $identity, $live]);
            $this->assertSame(['lock', 'write', 'flush', 'close'], array_slice($events, -4));
            $this->assertSame(["{\"user\":\"fixtur01\",\"outcome\":\"success\"}\n"], $payloads);
        }
    }

    /** Successful existing/new logs retain exact JSON bytes and the creation-only permission work. */
    public function testNativeSuccessPreservesPayloadAndOperationOrder(): void
    {
        $script = $this->fixture().<<<'PHP'
echo json_encode([auditObserve(true, false), auditObserve(true, true)]);
PHP;
        foreach ($this->pmssRunInlinePhpJson($script) as $index => [$result, $identity, $live, $events, $payloads]) {
            $expected = ['open', 'stat'];
            if ($index === 1) $expected = array_merge($expected, ['chmod', 'chgrp']);
            $this->assertSame([true, true, false, array_merge($expected, ['lock', 'write', 'flush', 'close'])],
                [$result, $identity, $live, $events]);
            $this->assertSame(["{\"user\":\"fixtur01\",\"outcome\":\"success\"}\n"], $payloads);
        }
    }

    /** Earlier refusals still close once; lock/short-write failures skip later output stages. */
    public function testEarlierFailuresRemainFailuresRegardlessOfCloseResult(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['stat', 'chmod', 'chgrp', 'lock', 'write', 'flush'] as $phase) {
    foreach ([false, true] as $closed) $rows[] = auditObserve($closed, true, $phase);
}
echo json_encode($rows);
PHP;
        $prefix = ['open'];
        $expected = [];
        foreach (['stat', 'chmod', 'chgrp', 'lock', 'write', 'flush'] as $phase) {
            $prefix[] = $phase;
            foreach ([false, true] as $closed) $expected[] = array_merge($prefix, ['close']);
        }
        foreach ($this->pmssRunInlinePhpJson($script) as $index => [$result, $identity, $live, $events]) {
            $this->assertSame([false, true, false, $expected[$index]], [$result, $identity, $live, $events]);
        }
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
        foreach ($this->pmssRunInlinePhpJson($script) as [$result, $identity, $live, $events]) {
            $this->assertSame([null, true, false, 'close'], [$result, $identity, $live, end($events)]);
        }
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
function flock($handle, $mode) { return observe('lock', $GLOBALS['falseAt'] !== 'lock'); }
function fwrite($handle, $bytes) {
    $GLOBALS['payloads'][] = $bytes;
    return observe('write', strlen($bytes) - ($GLOBALS['falseAt'] === 'write' ? 1 : 0));
}
function fflush($handle) { return observe('flush', $GLOBALS['falseAt'] !== 'flush'); }
function fclose($handle) { \fclose($handle); return observe('close', $GLOBALS['closed']); }
function auditObserve($closed, $created, $falseAt = '', $reset = true) {
    if ($reset) caseStart([], null);
    $GLOBALS['closed'] = $closed; $GLOBALS['created'] = $created;
    $GLOBALS['falseAt'] = $falseAt; $GLOBALS['payloads'] = [];
    return array_merge(operationTrace(__NAMESPACE__.'\\pmssRestartUserLogWrite',
        [['user' => 'fixtur01', 'outcome' => 'success'], '/fixture/restart.log']), [$GLOBALS['payloads']]);
}
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/restartLog.php', 'RestartAuditCloseFixture');
    }
}
