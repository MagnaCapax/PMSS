<?php
/** Verify boolean probe evidence in scripts/lib/blockDeviceLeaves.php without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/TextContainerTestCase.php';
require_once __DIR__.'/../../testing/outputFixture.php';

class BlockDeviceLeavesProbeSafetyTest extends TextContainerTestCase
{
    /** Neither truthy nor falsey substitutes can select a branch or certify a leaf. */
    public function testMalformedProbesStopBeforeDerivedLookups(): void
    {
        $expected = [];
        foreach (['directory', 'partition', 'parent'] as $phase) {
            $expected = array_merge($expected, array_fill(0, 24,
                [['leaves' => [], 'complete' => false], $this->prefix($phase)]));
        }
        $this->assertSame([[$expected, 0], true, false, 0, 0, 0], $this->pmssRunTextContainerRowsFixture($this->fixture(), 'true', <<<'PHP'
    foreach (['directory', 'partition', 'parent'] as $phase) {
        foreach (array_merge([null, 0, 1, -1, 0.0, 1.0, 1.5, INF, -INF, NAN, '', '0', '1', 'true', 'false'], $containers) as $value) {
            $rows[] = walkObserve($phase, $value);
        }
    }
PHP, [], 'conversion fault', '[$rows, ftell($stream)]'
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
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingCaseRowsSource(['directory', 'partition', 'parent'], <<<'PHP'
    foreach ([null, 0, 1, '', 'true', []] as $value) $rows[] = walkObserve($case, $value, true);
PHP
        )));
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
        ], $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingCaseRowsSource(['directory', 'partition', 'parent'], <<<'PHP'
    foreach ([true, false] as $value) $rows[] = walkObserve($case, $value);
PHP
        )));
    }

    /** The guard must not replace or swallow faults thrown by a probe. */
    public function testProbeThrowablesPropagateUnchanged(): void
    {
        $expected = [];
        foreach (['directory', 'partition', 'parent'] as $phase) {
            $expected = array_merge($expected, array_fill(0, 2, [true, $this->prefix($phase)]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingCaseRowsSource(['directory', 'partition', 'parent'], <<<'PHP'
    foreach ([new \RuntimeException('probe'), new \Error('probe')] as $failure) {
        [, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\walkObserve', [$case, true, false, $failure]);
        $rows[] = [$caught === $failure, $GLOBALS['events']];
    }
PHP
        )));
    }

    /** A fault after one valid sibling must not publish partial success or visit later siblings. */
    public function testBranchThrowablesStopAfterEarlierSibling(): void
    {
        $expected = [];
        foreach (['directory', 'partition', 'parent'] as $phase) {
            $events = array_merge([['visit', 'top0'], ['dir', '/fixture/sys/top0'],
                ['glob', '/fixture/sys/top0/slaves/*']], $this->leaf('left0'), $this->prefix($phase));
            $expected = array_merge($expected, array_fill(0, 2, [null, true, $events]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingCaseRowsSource(['directory', 'partition', 'parent'], <<<'PHP'
    foreach ([new \RuntimeException('branch'), new \Error('branch')] as $failure) {
        [$result, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\walkObserve', [$case, true, true, $failure]);
        $rows[] = [$result, $caught === $failure, $GLOBALS['events']];
    }
PHP
        )));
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
        return $this->pmssInputObservationFixture('BlockDeviceLeavesProbeFixture',
            'scripts/lib/blockDeviceLeaves.php', <<<'PHP'
function is_dir($path) {
    $phase = $path === '/fixture/sys/sda1' ? 'directory' : ($path === '/fixture/sys/sda' ? 'parent' : 'other');
    return observe(['dir', $path], $GLOBALS['phase'] === $phase ? $GLOBALS['value'] : true, $phase);
}
function is_file($path) {
    $value = $path === '/fixture/sys/sda1/partition'
        ? ($GLOBALS['phase'] === 'partition' ? $GLOBALS['value'] : $GLOBALS['phase'] === 'parent') : false;
    return observe(['file', $path], $value, $path === '/fixture/sys/sda1/partition' ? 'partition' : 'other');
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
PHP
        );
    }
}
