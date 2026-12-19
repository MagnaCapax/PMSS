<?php
/** Verify root-cleanup CLI disk-space evidence with discovery, deletion and reporting intercepted. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';

class RootCleanupCliSpaceSafetyTest extends InputObservationTestCase
{
    /** Unavailable initial observations retain the unknown-capacity no-op before discovery. */
    public function testMalformedInitialReadingsCannotCertifySpacePressure(): void
    {
        $rows = $this->fixture(<<<'PHP'
foreach ($invalid as $value) {
    $rows[] = cleanup($value, 10000, ['--apply']);
    $rows[] = cleanup(500, $value, ['--apply']);
}
$rows[] = $object->calls;
PHP
        );
        $expected = array_fill(0, 36, [[0, [['free', '/'], ['total', '/']]],
            "Root use 0% < --min-pct 90%: nothing to do (use --force to override).\n"]);
        $expected[] = 0;
        $this->assertSame($expected, $rows);
    }

    /** Quiet, unknown capacity and explicit overrides keep the existing option policy. */
    public function testQuietAndExplicitOverridesRetainTheirContracts(): void
    {
        $rows = $this->fixture(<<<'PHP'
$rows[] = cleanup(false, 10000);
$rows[] = cleanup(500, 0);
$rows[] = cleanup(false, 10000, ['--apply', '--force', '--quiet']);
$rows[] = cleanup(false, 10000, ['--apply', '--min-pct=0', '--quiet']);
$rows[] = cleanup(500, false, ['--apply', '--force', '--quiet']);
PHP
        );
        $noop = [[0, [['free', '/'], ['total', '/']]], ''];
        $this->assertSame([$noop, $noop, $this->applied(0, 80), $this->applied(0, 80),
            $this->applied(0, 0, 0)], $rows);
    }

    /** Native zero, fractional bytes and percentage rounding retain their threshold decisions. */
    public function testUsableReadingsRetainRoundingAndThresholds(): void
    {
        $rows = $this->fixture(<<<'PHP'
foreach ([0, 0.0, 500, 500.9, 1000.0, 1049.0, 1051.0, 10000.0] as $free) {
    $rows[] = cleanup($free, 10000.9);
}
PHP
        );
        $noop = [[0, [['free', '/'], ['total', '/']]], ''];
        $this->assertSame([$this->applied(100, 80), $this->applied(100, 80),
            $this->applied(95, 80), $this->applied(95, 80), $this->applied(90, 80),
            $this->applied(90, 80), $noop, $noop], $rows);
    }

    /** Invalid final reads cannot report a full root filesystem after cleanup. */
    public function testMalformedAuditReadingsUseTheUnknownFallback(): void
    {
        $rows = $this->fixture(<<<'PHP'
foreach ($invalid as $value) $rows[] = cleanup(500, 10000, ['--apply', '--quiet'], $value);
$rows[] = $object->calls;
PHP
        );
        $expected = array_fill(0, 18, $this->applied(95, 0));
        $expected[] = 0;
        $this->assertSame($expected, $rows);
    }

    /** Final native values retain zero handling and truncation without affecting cleanup order. */
    public function testUsableAuditReadingsRetainTheirPercentages(): void
    {
        $rows = $this->fixture(<<<'PHP'
foreach ([0, 0.0, 500.9, 10000.0] as $free) $rows[] = cleanup(500, 10000, ['--apply', '--quiet'], $free);
PHP
        );
        $this->assertSame([$this->applied(95, 100), $this->applied(95, 100),
            $this->applied(95, 95), $this->applied(95, 0)], $rows);
    }

    /** Observation exceptions and errors still propagate as the original object. */
    public function testObservationThrowablesRetainTheirIdentity(): void
    {
        $rows = $this->fixture(<<<'PHP'
foreach (['free', 'total', 'after'] as $phase) foreach ([new \RuntimeException('probe'), new \Error('probe')] as $fault) {
    $GLOBALS['faults'] = [$phase => $fault];
    try { cleanup(500, 10000); $rows[] = false; }
    catch (\Throwable $caught) { $rows[] = $caught === $fault; }
}
PHP
        );
        $this->assertSame(array_fill(0, 6, true), $rows);
    }

    /** Expected effects derive from the CLI contract, including the audit's before/after fields. */
    private function applied(int $before, int $after, int $total = 10000): array
    {
        return [[0, [['free', '/'], ['total', '/'], 'rotated', 'atop', 'scratch',
            ['apply', 200], ['security', $total], ['after', '/'], ['report', $before, $after]]], ''];
    }

    /** Run scripts/lib/rootCleanup/cli.php and spaceObservation.php with every host effect intercepted. */
    private function fixture(string $body): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssInputObservationFixture('RootCleanupCliSpaceFixture',
            'scripts/lib/rootCleanup/cli.php', 'require_once '.var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';'.<<<'PHP'
function disk_free_space($path) {
    $phase = $GLOBALS['reads']++ === 0 ? 'free' : 'after';
    return observe([$phase, $path], $GLOBALS[$phase], $phase);
}
function disk_total_space($path) { return observe(['total', $path], $GLOBALS['total'], 'total'); }
function pmssSafeRootCleanupCollectRotatedLogs($days, $now) { return observe('rotated', []); }
function pmssSafeRootCleanupCollectAtopLogs($days, $now) { return observe('atop', []); }
function pmssSafeRootCleanupCollectDistUpgradeTmp() { return observe('scratch', []); }
function pmssSafeRootCleanupPathBytes($path) { return 0; }
function pmssSafeRootCleanupDefaultJournalDir() { return '/var/log/journal'; }
function pmssSafeRootCleanupApply($candidates, $journalMb) { return observe(['apply', $journalMb], ['rotated_logs' => 0], 'apply'); }
function pmssSafeRootCleanupApplySecurityLogs($security, $floor, $total) { return observe(['security', $total], [], 'security'); }
function pmssSafeRootCleanupReportApplied($entry, $path, $quiet) { observe(['report', $entry['root_use_pct_before'], $entry['root_use_pct_after']], null, 'report'); }
function gethostname() { return 'fixture-host'; }
function cleanup($free, $total, $args = ['--apply', '--quiet'], $after = 2000) {
    $GLOBALS['free'] = $free; $GLOBALS['total'] = $total; $GLOBALS['after'] = $after; $GLOBALS['reads'] = 0;
    return \pmssTestingStdoutCapture(static function () use ($args) {
        return operationObserve(__NAMESPACE__.'\\pmssSafeRootCleanupMain', [array_merge(['safeRootCleanup.php'], $args)]);
    });
}
$object = \pmssTestingStringableValue('500', new \Error('conversion'));
$handle = fopen('php://memory', 'w+');
$invalid = [false, null, true, '0', '500', '', [], [100], new \stdClass(), $object,
    -1, -1.0, INF, -INF, NAN, (float) PHP_INT_MAX, PHP_INT_MAX, $handle];
PHP
            ).FunctionObservationTestCase::pmssObservationRowsSource($body."\nfclose(\$handle);"));
    }
}
