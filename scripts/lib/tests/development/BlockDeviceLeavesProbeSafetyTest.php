<?php
/** Verify boolean probe evidence in scripts/lib/blockDeviceLeaves.php without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class BlockDeviceLeavesProbeSafetyTest extends TestCase
{
    /** Neither truthy nor falsey substitutes can select a branch or certify a leaf. */
    public function testMalformedProbesStopBeforeDerivedLookups(): void
    {
        $expected = [];
        foreach (['directory', 'partition', 'parent'] as $phase) {
            $expected = array_merge($expected, array_fill(0, 24,
                [['leaves' => [], 'complete' => false], $this->prefix($phase)]));
        }
        $this->assertSame([[$expected, 0], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('true', static function ($containers, $stream) {
    $rows = [];
    foreach (['directory', 'partition', 'parent'] as $phase) {
        foreach (array_merge([null, 0, 1, -1, 0.0, 1.0, 1.5, INF, -INF, NAN, '', '0', '1', 'true', 'false'], $containers) as $value) {
            $rows[] = walkObserve($phase, $value);
        }
    }
    return [$rows, ftell($stream)];
}));
PHP
        ));
    }

    /** Failed evidence leaves both earlier and later valid sibling branches intact. */
    public function testMalformedBranchPreservesSiblingOrder(): void
    {
        $expected = [];
        foreach (['directory', 'partition', 'parent'] as $phase) {
            $events = array_merge([['visit', 'top0'], ['dir', '/fixture/sys/top0'],
                ['glob', '/fixture/sys/top0/slaves/*']], $this->leaf('left0'), $this->prefix($phase), $this->leaf('right0'));
            $expected = array_merge($expected, array_fill(0, 6, [['leaves' => ['left0', 'right0'], 'complete' => false], $events]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (['directory', 'partition', 'parent'] as $phase) {
    foreach ([null, 0, 1, '', 'true', []] as $value) $rows[] = walkObserve($phase, $value, true);
}
echo json_encode($rows);
PHP
        ));
    }

    /** Native false retains partition fallback; native true retains each normal branch. */
    public function testNativeBooleansRetainResultsAndProbeOrder(): void
    {
        $this->assertSame([
            [['leaves' => ['sda1'], 'complete' => true], $this->prefix('partition')],
            [['leaves' => ['sda'], 'complete' => true], array_merge($this->prefix('directory'),
                [['glob', '/fixture/sys/*/sda1/partition']], $this->leaf('sda'))],
            [['leaves' => ['sda'], 'complete' => true], $this->prefix('parent')],
            [['leaves' => ['sda1'], 'complete' => true], $this->prefix('partition')],
            [['leaves' => ['sda'], 'complete' => true], $this->prefix('parent')],
            [['leaves' => [], 'complete' => false], $this->prefix('parent')],
        ], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (['directory', 'partition', 'parent'] as $phase) {
    foreach ([true, false] as $value) $rows[] = walkObserve($phase, $value);
}
echo json_encode($rows);
PHP
        ));
    }

    /** The guard must not replace or swallow faults thrown by a probe. */
    public function testProbeThrowablesPropagateUnchanged(): void
    {
        $expected = [];
        foreach (['directory', 'partition', 'parent'] as $phase) {
            $expected = array_merge($expected, array_fill(0, 2, [true, $this->prefix($phase)]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (['directory', 'partition', 'parent'] as $phase) {
    foreach ([new \RuntimeException('probe'), new \Error('probe')] as $failure) {
        $caught = null;
        try { walkObserve($phase, true, false, $failure); } catch (\Throwable $error) { $caught = $error; }
        $rows[] = [$caught === $failure, $GLOBALS['events']];
    }
}
echo json_encode($rows);
PHP
        ));
    }

    private function prefix(string $phase): array
    {
        $events = [['visit', 'sda1'], ['dir', '/fixture/sys/sda1']];
        if ($phase === 'directory') return $events;
        $events = array_merge($events, [['glob', '/fixture/sys/sda1/slaves/*'], ['file', '/fixture/sys/sda1/partition']]);
        return $phase === 'partition' ? $events : array_merge($events, [['real', '/fixture/sys/sda1'], ['dir', '/fixture/sys/sda']]);
    }

    private function leaf(string $name): array
    {
        return [['visit', $name], ['dir', '/fixture/sys/'.$name], ['glob', '/fixture/sys/'.$name.'/slaves/*'],
            ['file', '/fixture/sys/'.$name.'/partition']];
    }

    /** Intercept every filesystem operation; shared containers expose conversions and consumption. */
    private function fixture(): string
    {
        return \PMSS\Testing\ProcessFixture\source('BlockDeviceLeavesProbeFixture', ['observe', 'operationObserve'])
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function is_dir($path) {
    $phase = $path === '/fixture/sys/sda1' ? 'directory' : ($path === '/fixture/sys/sda' ? 'parent' : 'other');
    return observe(['dir', $path], $GLOBALS['phase'] === $phase ? $GLOBALS['value'] : true, $phase);
}
function is_file($path) {
    $value = $path === '/fixture/sys/sda1/partition'
        ? ($GLOBALS['phase'] === 'partition' ? $GLOBALS['value'] : $GLOBALS['phase'] === 'parent') : false;
    return observe(['file', $path], $value, 'partition');
}
function realpath($path) { return observe(['real', $path], '/kernel/sda/sda1', 'real'); }
function glob($pattern) {
    $paths = $pattern === '/fixture/sys/*/sda1/partition' ? ['/fixture/sys/sda/sda1/partition'] : [];
    if ($pattern === '/fixture/sys/top0/slaves/*') $paths = array_map(static function ($name) {
        return '/fixture/sys/top0/slaves/'.$name;
    }, ['left0', 'sda1', 'right0']);
    return observe(['glob', $pattern], $paths, 'glob');
}
function walkObserve($phase, $value, $stack = false, $failure = null) {
    $GLOBALS['phase'] = $phase; $GLOBALS['value'] = $value;
    $GLOBALS['faults'] = $failure === null ? [] : [$phase => $failure];
    return operationObserve(__NAMESPACE__.'\\pmssBlockDeviceLeaves', [$stack ? 'top0' : 'sda1', '/fixture/sys',
        __NAMESPACE__.'\\glob', static function ($name) { observe(['visit', $name], null, 'visit'); }]);
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/blockDeviceLeaves.php', 'BlockDeviceLeavesProbeFixture');
    }
}
