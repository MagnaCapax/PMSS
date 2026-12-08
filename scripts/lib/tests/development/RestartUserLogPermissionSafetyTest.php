<?php
/** Verify restart audit permission evidence and cleanup without host filesystem operations. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RestartUserLogPermissionSafetyTest extends TestCase
{
    /** A failed lookup cannot pass the writable-bit mask as zero; containers are never coerced. */
    public function testMalformedPermissionsRefuseBeforeOpeningEitherKindOfLog(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([false, null, true, 0.0, 1.0, 1.5, INF, -INF, NAN, '', '0', '493', [], [0755], new \stdClass()] as $mode) {
    foreach ([false, true] as $created) $rows[] = auditObserve(['perms' => $mode], $created);
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 30, [false, true, false, ['owner', 'perms'], []]), $this->pmssRunInlinePhpJson($script));
    }

    /** The root-owner requirement still short circuits before reading permissions. */
    public function testOwnerRefusalsAndWritableModesKeepTheirBoundaries(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([false, null, true, 0.0, '0', -1, 1, [], new \stdClass()] as $owner) $rows[] = auditObserve(['owner' => $owner]);
foreach ([0002, 0020, 0022, 0777, 0775, 0772] as $mode) $rows[] = auditObserve(['perms' => $mode]);
echo json_encode($rows);
PHP;
        $this->assertSame(array_merge(array_fill(0, 9, [false, true, false, ['owner'], []]),
            array_fill(0, 6, [false, true, false, ['owner', 'perms'], []])), $this->pmssRunInlinePhpJson($script));
    }

    /** Refused mutations skip later stages and close any stream already acquired. */
    public function testOnlyNativeTrueCompletesDirectoryAndPermissionChanges(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['mkdir', 'chmod', 'chgrp'] as $phase) {
    foreach ([false, null, 0, 1, -1, 0.0, 1.0, INF, NAN, '', '1', 'true', [], [true], new \stdClass()] as $status) {
        $rows[] = auditObserve([$phase => $status], true, $phase === 'mkdir');
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ([['mkdir'], ['owner', 'perms', 'open', 'stat', 'chmod', 'close'],
            ['owner', 'perms', 'open', 'stat', 'chmod', 'chgrp', 'close']] as $events) {
            $expected = array_merge($expected, array_fill(0, 15, [false, true, false, $events, []]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Successful native modes retain payload bytes, creation-only work and operation order. */
    public function testNativeSuccessPreservesExistingAndNewLogsAndParents(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([0, 0700, 0750, 0755, 01755, 0040755] as $mode) foreach ([false, true] as $created) {
    foreach ([false, true] as $missing) $rows[] = auditObserve(['perms' => $mode], $created, $missing);
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ([false, true] as $created) foreach ([false, true] as $missing) {
            $events = array_merge($missing ? ['mkdir'] : [], ['owner', 'perms', 'open', 'stat'],
                $created ? ['chmod', 'chgrp'] : [], ['lock', 'write', 'flush', 'close']);
            $expected[] = [true, true, false, $events, ["{\"outcome\":\"test\"}\n"]];
        }
        $this->assertSame(array_merge(...array_fill(0, 6, $expected)), $this->pmssRunInlinePhpJson($script));
    }

    /** Explicit custom paths retain their existing policy without default-directory probes. */
    public function testCustomPathsRetainTheirOwnDirectoryPolicy(): void
    {
        $script = $this->fixture().<<<'PHP'
echo json_encode(auditObserve(['owner' => false, 'perms' => false], false, false, '/fixture/restart.log'));
PHP;
        $this->assertSame([true, true, false, ['open', 'stat', 'lock', 'write', 'flush', 'close'],
            ["{\"outcome\":\"test\"}\n"]], $this->pmssRunInlinePhpJson($script));
    }

    /** Permission faults propagate unchanged and release the stream when one has been opened. */
    public function testPermissionThrowablesPreserveIdentityAndCleanup(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['mkdir', 'owner', 'perms', 'chmod', 'chgrp'] as $phase) {
    foreach ([new \RuntimeException($phase), new \Error($phase)] as $failure) {
        $rows[] = auditObserve([], true, $phase === 'mkdir', '/var/log/pmss/restartUser.log', [$phase => $failure]);
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ([['mkdir'], ['owner'], ['owner', 'perms'], ['owner', 'perms', 'open', 'stat', 'chmod', 'close'],
            ['owner', 'perms', 'open', 'stat', 'chmod', 'chgrp', 'close']] as $events) {
            array_push($expected, [null, true, false, $events, []], [null, true, false, $events, []]);
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Intercept scripts/lib/user/restartLog.php; only fixture-owned memory streams perform native I/O. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('RestartAuditPermissionFixture', ['caseStart', 'observe', 'operationTrace']).<<<'PHP'
function pmssPathSegmentsAreSafe(...$args) { return true; }
function is_link($path) { return false; }
function is_dir($path) { return !$GLOBALS['missing']; }
function is_file($path) { return true; }
function file_exists($path) { return !$GLOBALS['created']; }
function status($phase, $fallback) { return observe($phase, array_key_exists($phase, $GLOBALS['statuses']) ? $GLOBALS['statuses'][$phase] : $fallback); }
function mkdir(...$args) { return status('mkdir', true); }
function fileowner($path) { return status('owner', 0); }
function fileperms($path) { return status('perms', 0040755); }
function pmssFileOpenWithUmask(...$args) { observe('open'); return $GLOBALS['handles'][] = \pmssTestingMemoryStreamCreate(); }
function clearstatcache(...$args) {}
function fstat($handle) { return observe('stat', ['mode' => 0100640, 'dev' => 1, 'ino' => 2]); }
function lstat($path) { return ['mode' => 0100640, 'dev' => 1, 'ino' => 2]; }
function chmod(...$args) { return status('chmod', true); }
function chgrp(...$args) { return status('chgrp', true); }
function flock(...$args) { return observe('lock', true); }
function fwrite($handle, $bytes) { $GLOBALS['payloads'][] = $bytes; return observe('write', strlen($bytes)); }
function fflush($handle) { return observe('flush', true); }
function fclose($handle) { return observe('close', \fclose($handle)); }
function auditObserve(array $statuses = [], bool $created = false, bool $missing = false, string $path = '/var/log/pmss/restartUser.log', array $faults = []) {
    caseStart([], null);
    $GLOBALS['statuses'] = $statuses; $GLOBALS['created'] = $created; $GLOBALS['missing'] = $missing;
    $GLOBALS['faults'] = $faults; $GLOBALS['payloads'] = [];
    return array_merge(operationTrace(__NAMESPACE__.'\\pmssRestartUserLogWrite', [['outcome' => 'test'], $path]), [$GLOBALS['payloads']]);
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/restartLog.php', 'RestartAuditPermissionFixture');
    }
}
