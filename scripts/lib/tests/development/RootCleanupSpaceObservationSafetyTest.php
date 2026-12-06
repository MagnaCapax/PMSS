<?php
/** Verify security-log cleanup stops on unusable free-space observations without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RootCleanupSpaceObservationSafetyTest extends TestCase
{
    /** Intercept every filesystem operation; retain the real percentage calculation and removal loop. */
    private function fixture(string $body): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('RootCleanupSpaceObservationFixture', ['observe', 'operationObserve']).<<<'PHP'
function disk_free_space($path) {
    observe(['space', $path], null, 'space');
    if ($GLOBALS['samples'] === []) throw new \RuntimeException('Unexpected space read');
    return array_shift($GLOBALS['samples']);
}
function filemtime($path) { return $GLOBALS['mtimes'][$path]; }
function pmssSafeRootCleanupIsDeletableFile($path) { return observe(['guard', $path], $path !== ($GLOBALS['denied'] ?? null), 'guard'); }
function unlink($path) { return observe(['unlink', $path], $path !== ($GLOBALS['unlinkFailure'] ?? null), 'unlink'); }
// Freeze timestamp rendering so warning assertions do not depend on the host timezone.
function date($format, $time) { return 'fixture-time'; }
function pmssCliReturnWithStderr($message, $rc) { observe(['warning', $message, $rc], null, 'warning'); }
// The input order differs from age order, exposing any change to oldest-first removal.
$GLOBALS['mtimes'] = ['/var/log/auth.log.1' => 30, '/var/log/wtmp.1' => 10, '/var/log/users.log.1' => 20];
$security = ['/var/log/auth.log.1' => 10, '/var/log/wtmp.1' => 20, '/var/log/users.log.1' => 30];
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/rootCleanup/collect.php',
            'RootCleanupSpaceObservationFixture', ['apply.php']);
        return $this->pmssRunInlinePhpJson($script.$body);
    }

    /** A refused observation consumes one sample and never reaches a removal gate. */
    public function testUnusableReadingsStopBeforeAnyRemovalGate(): void
    {
        $rows = $this->fixture(<<<'PHP'
$rows = [];
foreach ([false, null, true, '', '0', '500', [], new \stdClass(), -1, -1.0,
    INF, -INF, NAN, (float) PHP_INT_MAX, PHP_INT_MAX] as $sample) {
    $GLOBALS['samples'] = [$sample, 0];
    [$removed, $events] = operationObserve(__NAMESPACE__.'\\pmssSafeRootCleanupApplySecurityLogs', [$security, 90, 10000]);
    $rows[] = [$removed, $events, count($GLOBALS['samples'])];
}
echo json_encode($rows);
PHP
        );
        $this->assertSame(array_fill(0, 15, [[], [['space', '/']], 1]), $rows);
    }

    /** Preserve numeric zero, float truncation, percentage rounding and unknown-capacity fallback. */
    public function testUsableReadingsKeepZeroFloatRoundingAndThresholdBehavior(): void
    {
        $cases = [[0, 90, 10000, 100], [0.0, 90, 10000, 100], [500, 90, 10000, 95],
            [500.9, 90, 10000, 95], [1000.0, 90, 10000, 90], [1049.0, 90, 10000, 90],
            [1051.0, 90, 10000, 89], [1000, 91, 10000, 90], [0, 90, 0, 0], [10000.0, 90, 10000, 0]];
        $body = '$cases = '.var_export($cases, true).';';
        $rows = $this->fixture($body.<<<'PHP'
$rows = [];
foreach ($cases as [$sample, $floor, $total, $percent]) {
    $GLOBALS['samples'] = [$sample];
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssSafeRootCleanupApplySecurityLogs', [['/var/log/auth.log.1' => 10], $floor, $total]);
}
echo json_encode($rows);
PHP
        );
        foreach ($cases as $index => [$sample, $floor, $total, $percent]) {
            $allowed = $percent >= $floor;
            $events = [['space', '/']];
            if ($allowed) $events = array_merge($events, $this->removalEvents('/var/log/auth.log.1', 10, $percent, $floor));
            $this->assertSame([$allowed ? ['/var/log/auth.log.1' => [10, 30]] : [], $events], $rows[$index]);
        }
    }

    /** Each removal needs a fresh usable observation; later samples cannot rescue a failed read. */
    public function testFailureBetweenRemovalsPreservesRemainingLogs(): void
    {
        $rows = $this->fixture(<<<'PHP'
$rows = [];
foreach ([false, -1, INF, NAN, (float) PHP_INT_MAX] as $sample) {
    $GLOBALS['samples'] = [500, $sample, 0];
    [$removed, $events] = operationObserve(__NAMESPACE__.'\\pmssSafeRootCleanupApplySecurityLogs', [$security, 90, 10000]);
    $rows[] = [$removed, $events, count($GLOBALS['samples'])];
}
echo json_encode($rows);
PHP
        );
        $events = array_merge([['space', '/']], $this->removalEvents('/var/log/wtmp.1', 20, 95), [['space', '/']]);
        $this->assertSame(array_fill(0, 5, [['/var/log/wtmp.1' => [20, 10]], $events, 1]), $rows);
    }

    /** Space pressure cannot bypass the path gate or turn failed unlinks into removals. */
    public function testValidObservationsRetainPathAndUnlinkGuardsInOldestFirstOrder(): void
    {
        $rows = $this->fixture(<<<'PHP'
$GLOBALS['samples'] = [500, 500, 500];
$GLOBALS['denied'] = '/var/log/wtmp.1'; $GLOBALS['unlinkFailure'] = '/var/log/users.log.1';
echo json_encode(operationObserve(__NAMESPACE__.'\\pmssSafeRootCleanupApplySecurityLogs', [$security, 90, 10000]));
PHP
        );
        $events = [['space', '/'], ['guard', '/var/log/wtmp.1'], ['space', '/'],
            ['guard', '/var/log/users.log.1'], ['unlink', '/var/log/users.log.1'], ['space', '/']];
        $this->assertSame([['/var/log/auth.log.1' => [10, 30]],
            array_merge($events, $this->removalEvents('/var/log/auth.log.1', 10, 95))], $rows);
    }

    /** Authorized removals retain the gate/unlink order and exact stderr warning bytes. */
    private function removalEvents(string $path, int $bytes, int $percent, int $floor = 90): array
    {
        return [['guard', $path], ['unlink', $path], ['warning',
            "WARNING: root use {$percent}% >= {$floor}% after all other cleanup: removed security log {$path} ("
                .$bytes." bytes, last written fixture-time)\n", 0]];
    }
}
