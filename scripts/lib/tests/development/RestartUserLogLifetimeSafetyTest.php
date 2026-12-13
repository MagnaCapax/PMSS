<?php
/** Verify restart audit stream lifetime in scripts/lib/user/restartLog.php without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RestartUserLogLifetimeSafetyTest extends TestCase
{
    /** Every retiring callback stops the append without retrying the stream or claiming completion. */
    public function testRetirementStopsAtEveryAuditBoundary(): void
    {
        $expected = [];
        foreach ([false, true] as $created) {
            $prefix = ['open'];
            foreach ($this->phases($created) as $phase) {
                $prefix[] = $phase;
                $expected[] = [false, true, false, $prefix];
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach ([false, true] as $created) foreach (phases($created) as $phase) {
    $rows[] = auditObserve($phase, $created);
}
echo json_encode($rows);
PHP));
    }

    /** A callback that closes then throws retains the exact exception or error without double-close. */
    public function testRetirementFaultsPreserveThrowableIdentity(): void
    {
        $expected = [];
        foreach ([false, true] as $created) {
            $prefix = ['open'];
            foreach ($this->phases($created) as $phase) {
                $prefix[] = $phase;
                foreach ([\RuntimeException::class, \Error::class] as $kind) {
                    $expected[] = [null, true, false, $prefix];
                }
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach ([false, true] as $created) foreach (phases($created) as $phase) {
    foreach ([\RuntimeException::class, \Error::class] as $kind) $rows[] = auditObserve($phase, $created, $kind);
}
echo json_encode($rows);
PHP));
    }

    /** Surviving streams keep existing/new log ordering, exact bytes and one successful close. */
    public function testLiveStreamsPreservePayloadAndCleanup(): void
    {
        $expected = [];
        foreach ([false, true] as $created) $expected[] = [
            [true, true, false, array_merge(['open'], $this->phases($created), ['close'])],
            "{\"user\":\"fixtur01\",\"outcome\":\"success\"}\n",
        ];
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach ([false, true] as $created) {
    $result = auditObserve('', $created);
    $rows[] = [$result, $GLOBALS['bytes']];
}
echo json_encode($rows);
PHP));
    }

    /** Creation-only mode and group callbacks remain between inode inspection and locking. */
    private function phases(bool $created): array
    {
        return array_merge(['cache', 'stat', 'path-stat'], $created ? ['chmod', 'chgrp'] : [], ['lock', 'write', 'flush']);
    }

    /** Intercept all host operations; only fixture-owned memory streams reach native stream calls. */
    private function fixture(): string
    {
        return \PMSS\Testing\ProcessFixture\source('RestartAuditLifetimeFixture', ['caseStart', 'observe', 'operationTrace'])
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/runtime/filesystem.php'), true).';'.<<<'PHP'
function pmssPathSegmentsAreSafe(...$args) { return true; }
function is_link($path) { return false; }
function is_dir($path) { return true; }
function is_file($path) { return true; }
function file_exists($path) { return !$GLOBALS['created']; }
function pmssFileOpenWithUmask(...$args) {
    observe('open');
    return $GLOBALS['handle'] = $GLOBALS['handles'][] = \pmssTestingMemoryStreamCreate();
}
function step($phase, $value = true) {
    if ($phase === $GLOBALS['retireAt']) \fclose($GLOBALS['handle']);
    return observe($phase, $value);
}
function clearstatcache(...$args) { step('cache'); }
function metadata() { return ['mode' => 0100640, 'dev' => 1, 'ino' => 2]; }
function fstat($handle) { \fstat($handle); return step('stat', metadata()); }
function lstat($path) { return step('path-stat', metadata()); }
function chmod(...$args) { return step('chmod'); }
function chgrp(...$args) { return step('chgrp'); }
function flock($handle, $mode) {
    if (!is_resource($handle)) throw new \RuntimeException('Lock attempted on retired stream');
    return step('lock');
}
function fwrite($handle, $bytes) { $GLOBALS['bytes'] .= $bytes; return step('write', \fwrite($handle, $bytes)); }
function fflush($handle) { return step('flush', \fflush($handle)); }
function fclose($handle) { return step('close', \fclose($handle)); }
function phases($created) {
    return array_merge(['cache', 'stat', 'path-stat'], $created ? ['chmod', 'chgrp'] : [], ['lock', 'write', 'flush']);
}
function auditObserve($retireAt, $created, $kind = null) {
    caseStart($kind === null ? [] : [$retireAt], $kind);
    $GLOBALS['created'] = $created; $GLOBALS['retireAt'] = $retireAt; $GLOBALS['bytes'] = '';
    return operationTrace(__NAMESPACE__.'\\pmssRestartUserLogWrite',
        [['user' => 'fixtur01', 'outcome' => 'success'], '/fixture/restart.log']);
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/restartLog.php', 'RestartAuditLifetimeFixture');
    }
}
