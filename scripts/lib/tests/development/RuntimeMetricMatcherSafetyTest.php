<?php
/** Verify runtime metric matcher failures without commands or host observations. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class RuntimeMetricMatcherSafetyTest extends TestCase
{
    public function testOnlyNativeSummaryMatchCanPublishAnAverage(): void
    {
        $this->assertSame(array_fill(0, 33, null), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (['partial', 'empty', 'missing'] as $summaryCaptures) {
    foreach ([false, null, 0, true, '1', 1.0, 2, -1, [], [1], 'matched'] as $summaryResult) {
        $rows[] = pmssIopingAverageMsFromOutput('min/avg/max/mdev = 0 ms / 1.25 ms / 2 ms / 0 ms');
    }
}
echo json_encode($rows);
PHP));
    }

    public function testNativeSummaryMatchingKeepsUnitsZeroAndNoMatch(): void
    {
        $this->assertSame([0.0, 0.125, 2.5, 500.0, null], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (['0 ms', '125 us', '2.5 MS', '.5 S', 'invalid'] as $average) {
    $rows[] = pmssIopingAverageMsFromOutput('min/avg/max/mdev = 0 ms / '.$average.' / 3 ms / 0 ms');
}
echo json_encode($rows, JSON_PRESERVE_ZERO_FRACTION);
PHP));
    }

    public function testFailedIopingExtractionCannotPublishPartialSamples(): void
    {
        $this->assertSame(array_fill(0, 15, []), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (['partial', 'empty', 'missing'] as $mode) {
    foreach (['time=125 us', 'time=1 ms', 'time=.5 S', 'time=0 ms', "time=1 ms\ntime=3 ms"] as $raw) {
        $rows[] = pmssIopingSamplesMsFromOutput($raw);
    }
}
echo json_encode($rows);
PHP));
    }

    public function testFailedDurationExtractionCannotPublishDurationOrFallbackQuota(): void
    {
        $this->assertSame(array_fill(0, 15, [null, null]), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (['partial', 'empty', 'missing'] as $mode) {
    foreach (['1us', '1.25ms', '1s 500ms', '2min 3h', '0s'] as $raw) {
        $rows[] = [pmssSystemdTimeSpanUsec($raw),
            pmssSystemdCpuQuotaPercent(['CPUQuotaPerSecUSec' => $raw])];
    }
}
echo json_encode($rows);
PHP));
    }

    public function testSuccessfulMatchersKeepUnitsOrderZeroAndQuotaProjection(): void
    {
        $this->assertSame([
            [[], [0.125], [1.0, 0.0, 500.0], []],
            [1.0, 1250.0, 1500000.0, 10920000000.0, 0.0], 150,
        ], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$mode = 'native';
echo json_encode([
    array_map(__NAMESPACE__.'\\pmssIopingSamplesMsFromOutput',
        ['', 'time=125 us', "time=1 ms\ntime=0 ms\ntime=.5 S", 'no samples']),
    array_map(__NAMESPACE__.'\\pmssSystemdTimeSpanUsec', ['1us', '1.25ms', '1s 500ms', '2min 3h', '0s']),
    pmssSystemdCpuQuotaPercent(['CPUQuotaPerSecUSec' => '1s 500ms']),
], JSON_PRESERVE_ZERO_FRACTION);
PHP));
    }

    public function testEarlyRefusalsAndBareDurationsDoNotNeedExtraction(): void
    {
        $this->assertSame([[[], null, null, null, null, null, 0.0, 42.0], 0],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$calls = 0;
echo json_encode([[
    pmssIopingSamplesMsFromOutput("time=1 ms\0"),
    pmssIopingAverageMsFromOutput("min/avg/max/mdev = 0 ms / 1 ms / 2 ms / 0 ms\0"),
    pmssSystemdTimeSpanUsec("1s\0"), pmssSystemdTimeSpanUsec(''),
    pmssSystemdTimeSpanUsec('infinity'), pmssSystemdTimeSpanUsec('invalid'),
    pmssSystemdTimeSpanUsec('0'), pmssSystemdTimeSpanUsec(' 42 '),
], $calls], JSON_PRESERVE_ZERO_FRACTION);
PHP));
    }

    public function testMatcherThrowablesRetainTheirIdentity(): void
    {
        $this->assertSame(array_fill(0, 6, true), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach ([new \RuntimeException('matcher fault'), new \Error('matcher fault')] as $fault) {
    foreach (['pmssIopingSamplesMsFromOutput' => 'time=1 ms', 'pmssSystemdTimeSpanUsec' => '1s',
        'pmssIopingAverageMsFromOutput' => 'min/avg/max/mdev = 0 ms / 1 ms / 2 ms / 0 ms'] as $name => $raw) {
        [, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\'.$name, [$raw]);
        $rows[] = $caught === $fault;
    }
}
echo json_encode($rows);
PHP));
    }

    /** Intercept extraction in scripts/lib/runtime/ioping.php and systemdProperties.php. */
    private function fixture(): string
    {
        return 'namespace RuntimeMetricMatcherFixture;require_once '
            .var_export($this->pmssRepoPath('scripts/lib/testing/filesystem.php'), true).';'.<<<'PHP'
$mode = 'native';
$calls = 0;
$fault = null;
$summaryResult = $summaryCaptures = 'native';
function preg_match($pattern, $subject, &$matches = null) {
    // Other metric syntax checks retain native matching and the existing extraction trace.
    if (strpos($pattern, '/min\\/avg') !== 0) return \preg_match($pattern, $subject, $matches);
    ++$GLOBALS['calls'];
    if ($GLOBALS['fault'] !== null) throw $GLOBALS['fault'];
    $result = \preg_match($pattern, $subject, $matches);
    // Keep populated captures on refusal too; status alone must gate their consumption.
    if ($GLOBALS['summaryCaptures'] === 'empty') $matches = [];
    if ($GLOBALS['summaryCaptures'] === 'missing') $matches = null;
    return $GLOBALS['summaryResult'] === 'native' ? $result : $GLOBALS['summaryResult'];
}
function preg_match_all($pattern, $subject, &$matches, $flags = 0) {
    ++$GLOBALS['calls'];
    if ($GLOBALS['fault'] !== null) throw $GLOBALS['fault'];
    $count = \preg_match_all($pattern, $subject, $matches, $flags);
    // Preserve native captures to model an engine error after partial progress.
    if ($GLOBALS['mode'] === 'empty') $matches = [];
    if ($GLOBALS['mode'] === 'missing') $matches = null;
    return $GLOBALS['mode'] === 'native' ? $count : false;
}
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/ioping.php', 'RuntimeMetricMatcherFixture')
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/systemdProperties.php', 'RuntimeMetricMatcherFixture');
    }
}
