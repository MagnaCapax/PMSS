<?php
/** Verify root-cleanup apply limits before destructive work, using intercepted system boundaries. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../rootCleanup/collect.php';

class RootCleanupApplyInputSafetyTest extends InputObservationTestCase
{
    /** Refuse undersized vacuum targets while retaining all unrelated cleanup classes. */
    public function testUndersizedJournalTargetsSkipOnlyJournalWork(): void
    {
        $this->assertSame(array_fill(0, 6, true), $this->fixture(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([PHP_INT_MIN, -1, 0, 1, 25, 49] as $target) {
    [$freed, $events] = operationObserve(__NAMESPACE__.'\\pmssSafeRootCleanupApply', [$candidates, $target]);
    $rows[] = $freed === ['apt_cache' => 40, 'journald' => 0, 'rotated_logs' => 9,
        'atop_logs' => 11, 'distupgrade_tmp' => 13] && $events === array_merge($aptEvents, $removalEvents);
}
PHP)));
    }

    /** The minimum and larger targets keep exact command bytes, measurement order and results. */
    public function testValidJournalTargetsKeepCanonicalWork(): void
    {
        $this->assertSame(array_fill(0, 6, true), $this->fixture(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([50, 51, 200, 500, 1024, PHP_INT_MAX] as $target) {
    [$freed, $events] = operationObserve(__NAMESPACE__.'\\pmssSafeRootCleanupApply', [$candidates, $target]);
    $rows[] = $freed === ['apt_cache' => 40, 'journald' => 40, 'rotated_logs' => 9,
        'atop_logs' => 11, 'distupgrade_tmp' => 13] && $events === array_merge($aptEvents,
        [['bytes', '/var/log/journal'], ['command', "journalctl --vacuum-size='".$target."M' 2>/dev/null"],
            ['bytes', '/var/log/journal']], $removalEvents);
}
PHP)));
    }

    /** Floors below the established last-resort limit cannot trigger sorting or filesystem probes. */
    public function testUnsafeSecurityFloorsStopBeforeProbes(): void
    {
        $this->assertSame(array_fill(0, 7, [[], []]), $this->fixture(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([PHP_INT_MIN, -1, 0, 1, 50, 88, 89] as $floor) {
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssSafeRootCleanupApplySecurityLogs',
        [['/var/log/auth.log.1' => 9, '/var/log/wtmp.1' => 11], $floor, 1000]);
}
PHP)));
    }

    /** Unknown capacity cannot certify pressure, even with a valid zero free-space reading. */
    public function testUnknownCapacityCannotAuthorizeSecurityRemoval(): void
    {
        $this->assertSame(array_fill(0, 9, [[], [['space', '/']]]), $this->fixture(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([PHP_INT_MIN, -1, 0] as $total) foreach ([90, 95, 100] as $floor) {
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssSafeRootCleanupApplySecurityLogs',
        [['/var/log/auth.log.1' => 9], $floor, $total]);
}
PHP)));
    }

    /** Valid capacity and inclusive floors retain the path gate, unlink and exact warning. */
    public function testValidSecurityBoundariesKeepRemovalResults(): void
    {
        $this->assertSame(array_fill(0, 6, true), $this->fixture(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([1, 1000, PHP_INT_MAX] as $total) foreach ([90, 100] as $floor) {
    [$removed, $events] = operationObserve(__NAMESPACE__.'\\pmssSafeRootCleanupApplySecurityLogs',
        [['/var/log/auth.log.1' => 9], $floor, $total]);
    $rows[] = $removed === ['/var/log/auth.log.1' => [9, 10]] && $events === [['space', '/'],
        ['mtime', '/var/log/auth.log.1'], ['guard', '/var/log/auth.log.1'], ['unlink', '/var/log/auth.log.1'],
        ['warning', "WARNING: root use 100% >= {$floor}% after all other cleanup: removed security log /var/log/auth.log.1 (9 bytes, last written fixture-time)\n", 0]];
}
PHP)));
    }

    /** Run scripts/lib/rootCleanup/apply.php with the real percentage calculation and no host I/O. */
    private function fixture(string $body): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssObservationFixture('RootCleanupApplyInputFixture',
            'scripts/lib/rootCleanup/apply.php', <<<'PHP'
// Paired measurements report reclaimed bytes without reading any host path.
function pmssSafeRootCleanupPathBytes($path) {
    $attempt = $GLOBALS['measurements'][$path] = ($GLOBALS['measurements'][$path] ?? 0) + 1;
    return observe(['bytes', $path], $attempt % 2 === 1 ? 100 : 60, 'bytes');
}
function shell_exec($command) { return observe(['command', $command], null, 'command'); }
function pmssSafeRootCleanupIsDeletableFile($path) { return observe(['guard', $path], true, 'guard'); }
function pmssSafeRootCleanupIsDistUpgradeTmp($path) { return observe(['scratch-guard', $path], true, 'guard'); }
function unlink($path) { return observe(['unlink', $path], true, 'unlink'); }
function file_exists($path) { return observe(['exists', $path], false, 'exists'); }
function filemtime($path) { return observe(['mtime', $path], 10, 'mtime'); }
function disk_free_space($path) { return observe(['space', $path], 0, 'space'); }
function date($format, $time) { return 'fixture-time'; }
function pmssCliReturnWithStderr($message, $rc) { observe(['warning', $message, $rc], null, 'warning'); }
// Exercise all first-tier classes so a refused journal target cannot hide later work.
$candidates = ['rotated_logs' => ['/var/log/fixture.log.1' => 9],
    'atop_logs' => ['/var/log/atop/atop_fixture' => 11],
    'distupgrade_tmp' => ['/var/tmp/mkinitramfs_fixture' => 13]];
$aptEvents = [['bytes', '/var/cache/apt/archives'], ['command', 'apt-get clean 2>/dev/null'],
    ['bytes', '/var/cache/apt/archives']];
$removalEvents = [['guard', '/var/log/fixture.log.1'], ['unlink', '/var/log/fixture.log.1'],
    ['guard', '/var/log/atop/atop_fixture'], ['unlink', '/var/log/atop/atop_fixture'],
    ['scratch-guard', '/var/tmp/mkinitramfs_fixture'],
    ['command', "rm -rf '/var/tmp/mkinitramfs_fixture' 2>/dev/null"], ['exists', '/var/tmp/mkinitramfs_fixture']];
PHP, ['observe', 'operationObserve'])
            .\pmssTestingFunctionExports(['pmssSafeRootCleanupRootUsePct'], 'RootCleanupApplyInputFixture').$body);
    }
}
