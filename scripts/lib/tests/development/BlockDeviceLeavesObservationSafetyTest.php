<?php
/** Validate acquired topology paths in scripts/lib/blockDeviceLeaves.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class BlockDeviceLeavesObservationSafetyTest extends TestCase
{
    /** No non-text observation may invoke conversion hooks or consume a stream. */
    public function testNonTextObservationsCannotSelectADevice(): void
    {
        $script = $this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('/fixture/sys/sda/sda1/partition', static function ($containers) {
    $rows = [];
    foreach (['parent', 'slave', 'real'] as $phase) {
        foreach (array_merge([null, false, true, 0, 1, -1, 1.5, INF, NAN], array_values($containers)) as $value) {
            $rows[] = walkObserve($phase, $value);
        }
    }
    return $rows;
}));
PHP;
        $expected = [];
        foreach (['parent', 'slave', 'real'] as $phase) {
            $expected = array_merge($expected, array_fill(0, 18, $this->refusal($phase)));
        }
        $this->assertSame([$expected, true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    /** Inspect every byte before path parsing can discard an affected component. */
    public function testEmptyAndNulContainingPathsRemainIncomplete(): void
    {
        $paths = ['parent' => '/fixture/sys/sda/sda1/partition', 'slave' => '/fixture/sys/dm-0/slaves/sda',
            'real' => '/kernel/sda/sda1'];
        $script = $this->fixture().'$paths = '.var_export($paths, true).';'.<<<'PHP'
$rows = [];
foreach ($paths as $phase => $path) {
    foreach (array_merge([''], iterator_to_array(\pmssTestingNulInsertions($path))) as $value) {
        $rows[] = walkObserve($phase, $value);
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($paths as $phase => $path) {
            $expected = array_merge($expected, array_fill(0, strlen($path) + 2, $this->refusal($phase)));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** A singleton without the native glob index supplies no partition path. */
    public function testMissingParentIndexStopsBeforeDerivedProbes(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([-1, 7, 'parent'] as $key) $rows[] = walkObserve('parent', [$key => '/fixture/sys/sda/sda1/partition'], true);
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 3, $this->refusal('parent')), $this->pmssRunInlinePhpJson($script));
    }

    /** Bad members leave both earlier and later valid sibling evidence intact. */
    public function testMalformedSlavePreservesValidSiblingOrder(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([null, false, 1, [], '', "/fixture/sys/dm-0/slaves/sda\0"] as $value) {
    $rows[] = walkObserve('slave', ['/fixture/sys/dm-0/slaves/sda', $value, '/fixture/sys/dm-0/slaves/sdb'], true);
}
echo json_encode($rows);
PHP;
        $events = array_merge($this->prefix('slave'), $this->leafEvents('sda'), $this->leafEvents('sdb'));
        $this->assertSame(array_fill(0, 6, [['leaves' => ['sda', 'sdb'], 'complete' => false], $events]),
            $this->pmssRunInlinePhpJson($script));
    }

    /** Keep native paths, partition mapping, repeated visits and leaf deduplication. */
    public function testValidObservationsRetainResultsAndProbeOrder(): void
    {
        $script = $this->fixture().<<<'PHP'
echo json_encode([walkObserve('parent', '/fixture/sys/sda/sda1/partition'),
    walkObserve('real', '/kernel/sda/sda1'),
    walkObserve('slave', ['/fixture/sys/dm-0/slaves/sda', '/fixture/sys/dm-0/slaves/sdb', '/fixture/sys/dm-0/slaves/sda'], true)]);
PHP;
        $this->assertSame([
            [['leaves' => ['sda'], 'complete' => true], array_merge($this->prefix('parent'), $this->leafEvents('sda'))],
            [['leaves' => ['sda'], 'complete' => true], array_merge($this->prefix('real'), [['dir', '/fixture/sys/sda']])],
            [['leaves' => ['sda', 'sdb'], 'complete' => true], array_merge($this->prefix('slave'),
                $this->leafEvents('sda'), $this->leafEvents('sdb'), $this->leafEvents('sda'))],
        ], $this->pmssRunInlinePhpJson($script));
    }

    /** Fixed traces distinguish acquisition from derived-device probes. */
    private function prefix(string $phase): array
    {
        $name = $phase === 'slave' ? 'dm-0' : 'sda1';
        $events = [['visit', $name], ['dir', '/fixture/sys/'.$name],
            ['glob', $phase === 'parent' ? '/fixture/sys/*/sda1/partition' : '/fixture/sys/'.$name.'/slaves/*']];
        return $phase === 'real' ? array_merge($events, [['file', '/fixture/sys/sda1/partition'],
            ['real', '/fixture/sys/sda1']]) : $events;
    }

    private function refusal(string $phase): array { return [['leaves' => [], 'complete' => false], $this->prefix($phase)]; }

    private function leafEvents(string $name): array
    {
        return [['visit', $name], ['dir', '/fixture/sys/'.$name], ['glob', '/fixture/sys/'.$name.'/slaves/*'],
            ['file', '/fixture/sys/'.$name.'/partition']];
    }

    /** Intercept every filesystem boundary; the optional globber retains caller scope. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('BlockDeviceLeavesObservationFixture', ['observe', 'operationObserve'])
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function is_dir($path) { return observe(['dir', $path], !($GLOBALS['phase'] === 'parent' && $path === '/fixture/sys/sda1'), 'dir'); }
function is_file($path) { return observe(['file', $path], $GLOBALS['phase'] === 'real' && $path === '/fixture/sys/sda1/partition', 'file'); }
function realpath($path) { return observe(['real', $path], $GLOBALS['value'], 'real'); }
function glob($pattern) {
    return observe(['glob', $pattern], $pattern === '/fixture/sys/*/sda1/partition'
        || $pattern === '/fixture/sys/dm-0/slaves/*' ? $GLOBALS['paths'] : [], 'glob');
}
function walkObserve($phase, $value, $list = false) {
    $GLOBALS['phase'] = $phase; $GLOBALS['value'] = $value; $GLOBALS['paths'] = $list ? $value : [$value];
    return operationObserve(__NAMESPACE__.'\\pmssBlockDeviceLeaves', [$phase === 'slave' ? 'dm-0' : 'sda1',
        '/fixture/sys', __NAMESPACE__.'\\glob', static function ($name) { observe(['visit', $name], null, 'visit'); }]);
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/blockDeviceLeaves.php', 'BlockDeviceLeavesObservationFixture');
    }
}
