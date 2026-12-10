<?php
/** Verify membership-file evidence for scripts/lib/runtime/system.php without host reads. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/runtime.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

final class RuntimeCgroupMembershipInputSafetyTest extends TestCase
{
    /** Export both real selectors beside an intercepted membership-file reader. */
    private function fixtureScript(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('CgroupMembershipFixture', ['observe']).'require_once '
            .var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';require_once '
            .var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function file($path, $flags) { return observe([$path, $flags], $GLOBALS['lines'], 'read'); }
PHP;
        return $script.\pmssTestingFunctionExports(['pmssCgroupSelfEntries', 'pmssCgroupSelfPath'],
            'CgroupMembershipFixture');
    }

    public function testMalformedRowsInvalidateTheWholeSnapshotWithoutConversion(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$observed = \pmssTestingTextContainerCapture('0::/fixture.slice', static function ($containers, $stream) {
    $checks = [];
    foreach (array_merge([null, false, true, 0, 1, -1, 0.0, 1.0, INF, NAN], array_values($containers)) as $row) {
        foreach ([[$row], ['2:cpu:/before', $row], [$row, '0::/after'], ['0::/early', $row]] as $lines) {
            $GLOBALS['lines'] = $lines;
            $checks[] = [pmssCgroupSelfEntries(), pmssCgroupSelfPath()] === [[], ''];
        }
    }
    return [!in_array(false, $checks, true), ftell($stream)];
});
echo json_encode($observed);
PHP;
        // Even a plausible stringable row cannot supply membership or run conversion hooks.
        $this->assertSame([[true, 0], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    public function testNulAnywhereInAnyRowPreventsPartialMembershipSelection(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$checks = [];
foreach (\pmssTestingNulInsertions('2:cpu,cpuacct:/fixture.slice') as $row) {
    foreach ([[$row], ['2:cpu:/before', $row], [$row, '0::/after'], ['0::/early', $row]] as $lines) {
        $GLOBALS['lines'] = $lines;
        $checks[] = [pmssCgroupSelfEntries(), pmssCgroupSelfPath()] === [[], ''];
    }
}
echo json_encode([!in_array(false, $checks, true)]);
PHP;
        // A corrupt late row also invalidates a previously parsed hierarchy-zero entry.
        $this->assertSame([true], $this->pmssRunInlinePhpJson($script));
    }

    public function testUnavailableCapturesAndUnusablePathsKeepTheirEmptyFallbacks(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$checks = [];
foreach ([null, false, true, 0, 1, '0::/fixture.slice', [], new \stdClass()] as $lines) {
    $events = [];
    $checks[] = [pmssCgroupSelfEntries(), pmssCgroupSelfPath(), $events] === [[], '',
        array_fill(0, 2, ['/proc/self/cgroup', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES])];
}
foreach (['', "\0", "\0/fixture/cgroup", "/fixture/cgroup\0", "/fixture/cg\0roup"] as $path) {
    $events = [];
    $checks[] = [pmssCgroupSelfEntries($path), pmssCgroupSelfPath($path), $events] === [[], '', []];
}
echo json_encode([!in_array(false, $checks, true)]);
PHP;
        $this->assertSame([true], $this->pmssRunInlinePhpJson($script));
    }

    public function testValidTextPreservesNormalizationOrderingAndSelection(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$checks = [];
$cpu = ['hierarchy' => '2', 'controllers' => ['cpu', 'cpuacct'], 'path' => '/fixture.slice'];
$zero = ['hierarchy' => '0', 'controllers' => [], 'path' => '/session.scope'];
foreach ([
    [[], [], ''],
    [['bad', '2:cpu:', '2:cpu:  ', ''], [], ''],
    [['2:cpu,cpuacct:/fixture.slice'], [$cpu], '/fixture.slice'],
    [[" 2 : cpu, ,cpuacct, : ///fixture.slice \t"], [$cpu], '/fixture.slice'],
    [['2:cpu,cpuacct:/fixture.slice', '0::/session.scope'], [$cpu, $zero], '/session.scope'],
    [['0::/session.scope', '2:cpu,cpuacct:/fixture.slice'], [$zero, $cpu], '/session.scope'],
    [['0::/session.scope', '0::/later'], [$zero, ['hierarchy' => '0', 'controllers' => [], 'path' => '/later']], '/session.scope'],
    [['bad', '2:cpu,cpuacct:/fixture.slice', '3:memory:/last:part'], [$cpu,
        ['hierarchy' => '3', 'controllers' => ['memory'], 'path' => '/last:part']], '/last:part'],
    [['4::/'], [['hierarchy' => '4', 'controllers' => [], 'path' => '/']], '/'],
] as [$lines, $expected, $path]) {
    $events = [];
    $checks[] = [pmssCgroupSelfEntries('/fixture/cgroup'), pmssCgroupSelfPath('/fixture/cgroup'), $events]
        === [$expected, $path, array_fill(0, 2, ['/fixture/cgroup', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES])];
}
echo json_encode([!in_array(false, $checks, true)]);
PHP;
        // Probe flags, byte normalization and legacy malformed-text skipping remain unchanged.
        $this->assertSame([true], $this->pmssRunInlinePhpJson($script));
    }
}
