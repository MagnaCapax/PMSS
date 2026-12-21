<?php
/** Verify root-cleanup apply faults stop subsequent destructive work without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';

class RootCleanupApplyFaultSafetyTest extends InputObservationTestCase
{
    // ADR 0224 retains apt, journal, rotated, atop and scratch order, including paired measurements.
    private const EVENTS = [
        ['bytes', '/var/cache/apt/archives'], ['command', 'apt-get clean 2>/dev/null'],
        ['bytes', '/var/cache/apt/archives'], ['bytes', '/var/log/journal'],
        ['command', "journalctl --vacuum-size='200M' 2>/dev/null"], ['bytes', '/var/log/journal'],
        ['guard', '/var/log/fixture.log.1'], ['unlink', '/var/log/fixture.log.1'],
        ['guard', '/var/log/atop/atop_fixture'], ['unlink', '/var/log/atop/atop_fixture'],
        ['scratch-guard', '/var/tmp/mkinitramfs_fixture'],
        ['command', "rm -rf '/var/tmp/mkinitramfs_fixture' 2>/dev/null"],
        ['exists', '/var/tmp/mkinitramfs_fixture'],
    ];

    /** A failed apt measurement or command cannot reach journald or candidate deletion. */
    public function testAptFaultsStopBeforeLaterCleanupClasses(): void
    {
        $this->assertFaults([1, 2, 3]);
    }

    /** Both journal measurements and its command preserve the original throwable. */
    public function testJournalFaultsStopBeforeCandidateDeletion(): void
    {
        $this->assertFaults([4, 5, 6]);
    }

    /** A guard or unlink fault cannot authorize the next log class or scratch command. */
    public function testLogFaultsStopBeforeLaterRemovals(): void
    {
        $this->assertFaults([7, 8, 9, 10]);
    }

    /** Scratch guard, command and post-removal probe faults cannot become success results. */
    public function testScratchFaultsDoNotReturnCompletedAccounting(): void
    {
        $this->assertFaults([11, 12, 13]);
    }

    /** Ordinary command return values retain measured accounting and the full removal sequence. */
    public function testNonThrowingCommandsKeepExistingReturnSemantics(): void
    {
        $rows = $this->fixture(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([null, false, '', 'fixture command output'] as $output) {
    $GLOBALS['commandOutput'] = $output;
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssSafeRootCleanupApply', [$candidates, 200]);
}
PHP
        ));
        $this->assertSame(array_fill(0, 4, [['apt_cache' => 0, 'journald' => 0,
            'rotated_logs' => 9, 'atop_logs' => 11, 'distupgrade_tmp' => 13], self::EVENTS]), $rows);
    }

    /** Exercise each boundary with both throwable families, comparing exact execution prefixes. */
    private function assertFaults(array $positions): void
    {
        $expected = [];
        foreach ($positions as $position) {
            foreach (['RuntimeException', 'Error'] as $kind) {
                $expected[] = [null, true, array_slice(self::EVENTS, 0, $position)];
            }
        }
        $rows = $this->fixture('$positions = '.var_export($positions, true).';'.FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ($positions as $position) foreach (caseKinds([$position]) as $kind) {
    [[$result, $caught], $events] = operationObserve('pmssTestingOperationCapture',
        [__NAMESPACE__.'\\pmssSafeRootCleanupApply', [$candidates, 200]]);
    $rows[] = [$result, $caught === $GLOBALS['faults'][$position], $events];
}
PHP
        ));
        $this->assertSame($expected, $rows);
    }

    /** Execute scripts/lib/rootCleanup/apply.php with every reachable system boundary intercepted. */
    private function fixture(string $body): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssObservationFixture('RootCleanupApplyFaultFixture',
            'scripts/lib/rootCleanup/apply.php', <<<'PHP'
function pmssSafeRootCleanupPathBytes($path) { return observeNumbered(['bytes', $path], 0); }
function shell_exec($command) { return observeNumbered(['command', $command], $GLOBALS['commandOutput'] ?? null); }
function pmssSafeRootCleanupIsDeletableFile($path) { return observeNumbered(['guard', $path], true); }
function pmssSafeRootCleanupIsDistUpgradeTmp($path) { return observeNumbered(['scratch-guard', $path], true); }
function unlink($path) { return observeNumbered(['unlink', $path], true); }
function file_exists($path) { return observeNumbered(['exists', $path], false); }
$candidates = ['rotated_logs' => ['/var/log/fixture.log.1' => 9],
    'atop_logs' => ['/var/log/atop/atop_fixture' => 11],
    'distupgrade_tmp' => ['/var/tmp/mkinitramfs_fixture' => 13]];
PHP, ['observeNumbered', 'operationObserve', 'caseKinds']).$body);
    }
}
