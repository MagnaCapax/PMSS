<?php
/** Verify bounded recursion in scripts/lib/blockDeviceLeaves.php without host filesystem probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/outputFixture.php';

class BlockDeviceLeavesTraversalLimitSafetyTest extends InputObservationTestCase
{
    /** Both recursive paths accept depth eight and refuse depth nine before callbacks or probes. */
    public function testChainsKeepTheExactDepthBoundary(): void
    {
        foreach (['slave', 'parent'] as $mode) {
            $cases = $expected = [];
            foreach ([0, 1, 7, 8, 9, 12] as $end) {
                $graph = $events = [];
                for ($index = 0; $index <= $end; ++$index) {
                    $graph['node'.$index] = $index === $end ? [] : ['node'.($index + 1)];
                    if ($index <= 8) $events = array_merge($events, $index === $end
                        ? $this->leaf('node'.$index) : $this->branch('node'.$index, $mode));
                }
                $cases[] = ['node0', $graph];
                $expected[] = [['leaves' => $end <= 8 ? ['node'.$end] : [], 'complete' => $end <= 8], $events];
            }
            $this->assertSame($expected, $this->walk($cases, $mode));
        }
    }

    /** Self-loops and longer cycles share the same finite budget in either discovery path. */
    public function testCyclesStopWithoutCertifyingALeaf(): void
    {
        foreach (['slave', 'parent'] as $mode) {
            $cases = $expected = [];
            foreach ([1, 2, 3] as $length) {
                $graph = $events = [];
                for ($index = 0; $index < $length; ++$index) $graph['node'.$index] = ['node'.(($index + 1) % $length)];
                for ($depth = 0; $depth <= 8; ++$depth) $events = array_merge($events, $this->branch('node'.($depth % $length), $mode));
                $cases[] = ['node0', $graph];
                $expected[] = [['leaves' => [], 'complete' => false], $events];
            }
            $this->assertSame($expected, $this->walk($cases, $mode));
        }
    }

    /** An exhausted branch cannot erase earlier evidence or skip a later valid sibling. */
    public function testCycleRetainsLeavesOnBothSides(): void
    {
        $events = array_merge($this->branch('top0'), $this->leaf('left0'));
        for ($depth = 1; $depth <= 8; ++$depth) $events = array_merge($events, $this->branch('loop0'));
        $events = array_merge($events, $this->leaf('right0'));
        // A later invocation must discard partial leaves and the incomplete flag.
        $this->assertSame([[['leaves' => ['left0', 'right0'], 'complete' => false], $events],
            [['leaves' => ['fresh0'], 'complete' => true], $this->leaf('fresh0')]],
            $this->walk([['top0', ['top0' => ['left0', 'loop0', 'right0'],
                'left0' => [], 'loop0' => ['loop0'], 'right0' => []]], ['fresh0', ['fresh0' => []]]]));
    }

    /** Depth belongs to the current branch; a previously refused node remains reachable by a short path. */
    public function testLaterBranchGetsItsOwnDepthBudget(): void
    {
        $graph = ['top0' => ['node0', 'short0'], 'short0' => ['node8']];
        $events = $this->branch('top0');
        for ($index = 0; $index <= 8; ++$index) {
            $graph['node'.$index] = $index === 8 ? [] : ['node'.($index + 1)];
            if ($index < 8) $events = array_merge($events, $this->branch('node'.$index));
        }
        $events = array_merge($events, $this->branch('short0'), $this->leaf('node8'));
        $this->assertSame([[['leaves' => ['node8'], 'complete' => false], $events]], $this->walk([['top0', $graph]]));
    }

    /** Repeated subgraphs are visited again while published leaves retain first-discovery order. */
    public function testSharedSubgraphsKeepVisitsAndDeduplicateLeaves(): void
    {
        $graph = ['top0' => ['left0', 'right0'], 'left0' => ['shared0'], 'right0' => ['shared0'],
            'shared0' => ['disk0', 'disk1', 'disk0'], 'disk0' => [], 'disk1' => []];
        $events = $this->branch('top0');
        foreach (['left0', 'right0'] as $name) $events = array_merge($events, $this->branch($name),
            $this->branch('shared0'), $this->leaf('disk0'), $this->leaf('disk1'), $this->leaf('disk0'));
        $this->assertSame([[['leaves' => ['disk0', 'disk1'], 'complete' => true], $events]], $this->walk([['top0', $graph]]));
    }

    /** Literal traces describe the public callback and filesystem boundary, independent of fixture observations. */
    private function branch(string $name, string $mode = 'slave'): array
    {
        return [['visit', $name], ['dir', '/fixture/sys/'.$name], ['glob', $mode === 'parent'
            ? '/fixture/sys/*/'.$name.'/partition' : '/fixture/sys/'.$name.'/slaves/*']];
    }

    /** A terminal disk has one additional non-partition observation. */
    private function leaf(string $name): array
    {
        return array_merge($this->branch($name), [['file', '/fixture/sys/'.$name.'/partition']]);
    }

    /** Execute the real walker against an in-memory graph with every filesystem operation intercepted. */
    private function walk(array $cases, string $mode = 'slave'): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssObservationFixture('BlockDeviceLeavesTraversalLimitFixture',
            'scripts/lib/blockDeviceLeaves.php', <<<'PHP'
function is_dir($path) {
    $name = basename($path);
    return observe(['dir', $path], $GLOBALS['mode'] !== 'parent' || $GLOBALS['graph'][$name] === [], 'dir');
}
function is_file($path) { return observe(['file', $path], false, 'file'); }
function realpath($path) { throw new \RuntimeException('Unexpected canonical probe'); }
function glob($pattern) {
    $parent = basename($pattern) === 'partition';
    $name = basename(dirname($parent ? $pattern : dirname($pattern)));
    $paths = [];
    foreach ($GLOBALS['graph'][$name] as $child) $paths[] = $parent
        ? '/fixture/sys/'.$child.'/'.$name.'/partition' : '/fixture/sys/'.$name.'/slaves/'.$child;
    return observe(['glob', $pattern], $paths, 'glob');
}
function visit($name) {
    // Fail promptly if a broken runtime guard lets a cycle escape the expected budget.
    if (++$GLOBALS['visits'] > 40) throw new \RuntimeException('Traversal exceeded fixture budget');
    observe(['visit', $name], null, 'visit');
}
PHP
            ).'$mode = '.var_export($mode, true).';'.\pmssTestingCaseRowsSource($cases, <<<'PHP'
    [$device, $graph] = $case;
    $visits = 0;
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssBlockDeviceLeaves', [$device, '/fixture/sys',
        __NAMESPACE__.'\\glob', __NAMESPACE__.'\\visit']);
PHP
            ));
    }
}
