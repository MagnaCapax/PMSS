<?php
/** Verify root-cleanup removal evidence without host filesystem access or commands. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';

class RootCleanupRemovalEvidenceSafetyTest extends InputObservationTestCase
{
    /** Truthy substitutes cannot certify an unlink or generate a security-log warning. */
    public function testUnlinksRequireNativeSuccess(): void
    {
        $rows = $this->fixture(<<<'PHP'
foreach ([false, null, 0, 1, 1.5, '', 'true', [], [true], new \stdClass()] as $value) {
    [$freed, $events] = removal('logs', $value);
    $rows[] = $freed['rotated_logs'] === 0 && $freed['atop_logs'] === 0
        && array_column(array_slice($events, 2), 0) === ['guard', 'unlink', 'guard', 'unlink'];
    $rows[] = removal('security', $value) === [[], [['space', '/'], ['mtime', '/var/log/auth.log.1'],
        ['guard', '/var/log/auth.log.1'], ['unlink', '/var/log/auth.log.1']]];
}
PHP
        );
        $this->assertSame(array_fill(0, 20, true), $rows);
    }

    /** Unknown existence observations do not earn scratch-removal bytes. */
    public function testScratchAccountingRequiresNativeAbsence(): void
    {
        $rows = $this->fixture(<<<'PHP'
foreach ([null, true, 0, 1, 1.5, '', 'false', [], [false], new \stdClass()] as $value) {
    [$freed, $events] = removal('scratch', $value);
    $rows[] = $freed['distupgrade_tmp'] === 0 && array_slice($events, 2) === [
        ['guard', '/var/tmp/mkinitramfs_fixture'],
        ['command', "rm -rf '/var/tmp/mkinitramfs_fixture' 2>/dev/null"], ['exists', '/var/tmp/mkinitramfs_fixture']];
}
PHP
        );
        $this->assertSame(array_fill(0, 10, true), $rows);
    }

    /** A failed timestamp remains unknown; objects cannot supply it through conversion. */
    public function testMissingSecurityTimestampsStopBeforeTheDeletionGate(): void
    {
        $rows = $this->fixture(<<<'PHP'
$object = \pmssTestingStringableValue('10', new \Error('conversion'));
foreach ([false, null, true, 0.0, 10.5, '', '10', [], [10], new \stdClass(), $object] as $mtime) {
    $rows[] = removal('security', true, $mtime);
}
$rows[] = $object->calls;
PHP
        );
        $expected = array_fill(0, 11, [[], [['space', '/'], ['mtime', '/var/log/auth.log.1']]]);
        $expected[] = 0;
        $this->assertSame($expected, $rows);
    }

    /** Sorting cannot coerce corrupt metadata or hide the next valid security log. */
    public function testFailedTimestampDoesNotHideTheNextSecurityLog(): void
    {
        $rows = $this->fixture(<<<'PHP'
$GLOBALS['value'] = true; $GLOBALS['allowed'] = true;
$object = \pmssTestingStringableValue('10', new \Error('conversion'));
$security = ['/var/log/auth.log.1' => 17, '/var/log/wtmp.1' => 19];
foreach ([false, null, true, 0.0, 10.5, INF, NAN, '', '10', [], [10], new \stdClass(), $object] as $mtime) {
    $GLOBALS['mtime'] = $mtime;
    // Both discovery orders exercise corrupt metadata on either comparator operand.
    foreach ([$security, array_reverse($security, true)] as $candidates) {
        [$removed, $events] = operationObserve(__NAMESPACE__.'\\pmssSafeRootCleanupApplySecurityLogs', [$candidates, 90, 1000]);
        $rows[] = [$removed, array_values(array_filter($events, static function ($event) { return $event[0] === 'unlink'; }))];
    }
}
$rows[] = $object->calls;
PHP
        );
        $expected = array_fill(0, 26, [['/var/log/wtmp.1' => [19, 20]], [['unlink', '/var/log/wtmp.1']]]);
        $expected[] = 0;
        $this->assertSame($expected, $rows);
    }

    /** Native successes keep byte totals, timestamp boundaries and path-gate short-circuiting. */
    public function testValidResultsAndPathRefusalsKeepTheirBehavior(): void
    {
        $rows = $this->fixture(<<<'PHP'
$rows[] = removal('logs', true)[0];
$rows[] = removal('scratch', false)[0]['distupgrade_tmp'];
foreach ([PHP_INT_MIN, -1, 0, 10, PHP_INT_MAX] as $mtime) {
    [$removed, $events] = removal('security', true, $mtime);
    $rows[] = $removed === ['/var/log/auth.log.1' => [17, $mtime]] && end($events) === ['warning',
        "WARNING: root use 95% >= 90% after all other cleanup: removed security log /var/log/auth.log.1 (17 bytes, last written fixture-time)\n", 0];
}
foreach (['logs', 'scratch', 'security'] as $kind) {
    [$result, $events] = removal($kind, $kind !== 'scratch', 10, false);
    $rows[] = !in_array('unlink', array_column($events, 0), true)
        && !in_array('exists', array_column($events, 0), true) && !in_array('warning', array_column($events, 0), true);
}
PHP
        );
        $this->assertSame([['apt_cache' => 0, 'journald' => 0, 'rotated_logs' => 9, 'atop_logs' => 11,
            'distupgrade_tmp' => 0], 13, true, true, true, true, true, true, true, true], $rows);
    }

    /** Observation failures still propagate as the original exception or error. */
    public function testObservationThrowablesKeepTheirIdentity(): void
    {
        $rows = $this->fixture(<<<'PHP'
foreach (['logs' => ['unlink'], 'scratch' => ['exists'], 'security' => ['mtime', 'unlink']] as $kind => $phases) {
    foreach ($phases as $phase) foreach ([new \RuntimeException('probe'), new \Error('probe')] as $fault) {
        $GLOBALS['faults'] = [$phase => $fault];
        $rows[] = \pmssTestingOperationCapture(__NAMESPACE__.'\\removal', [$kind, $kind !== 'scratch'])[1] === $fault;
    }
}
PHP
        );
        $this->assertSame(array_fill(0, 8, true), $rows);
    }

    /** Intercept every external effect while executing both functions in scripts/lib/rootCleanup/apply.php. */
    private function fixture(string $body): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssInputObservationFixture('RootCleanupRemovalEvidenceFixture',
            'scripts/lib/rootCleanup/apply.php', <<<'PHP'
function pmssSafeRootCleanupPathBytes($path) { return 0; }
function pmssSafeRootCleanupRootUsePct($free, $total) { return 95; }
function pmssSafeRootCleanupIsDeletableFile($path) { return observe(['guard', $path], $GLOBALS['allowed'], 'guard'); }
function pmssSafeRootCleanupIsDistUpgradeTmp($path) { return pmssSafeRootCleanupIsDeletableFile($path); }
function unlink($path) { return observe(['unlink', $path], $GLOBALS['value'], 'unlink'); }
function file_exists($path) { return observe(['exists', $path], $GLOBALS['value'], 'exists'); }
function filemtime($path) { return observe(['mtime', $path], $path === '/var/log/wtmp.1' ? 20 : $GLOBALS['mtime'], 'mtime'); }
function disk_free_space($path) { return observe(['space', $path], 50, 'space'); }
function shell_exec($command) { return observe(['command', $command], null, 'command'); }
function date($format, $time) { return 'fixture-time'; }
function pmssCliReturnWithStderr($message, $rc) { observe(['warning', $message, $rc], null, 'warning'); }
function removal($kind, $value, $mtime = 10, $allowed = true) {
    $GLOBALS['value'] = $value; $GLOBALS['mtime'] = $mtime; $GLOBALS['allowed'] = $allowed;
    return $kind === 'security'
        ? operationObserve(__NAMESPACE__.'\\pmssSafeRootCleanupApplySecurityLogs', [['/var/log/auth.log.1' => 17], 90, 1000])
        : operationObserve(__NAMESPACE__.'\\pmssSafeRootCleanupApply', [[
            'rotated_logs' => $kind === 'logs' ? ['/var/log/fixture.log.1' => 9] : [],
            'atop_logs' => $kind === 'logs' ? ['/var/log/atop/atop_fixture' => 11] : [],
            'distupgrade_tmp' => $kind === 'scratch' ? ['/var/tmp/mkinitramfs_fixture' => 13] : []], 200]);
}
PHP
            ).FunctionObservationTestCase::pmssObservationRowsSource($body));
    }
}
