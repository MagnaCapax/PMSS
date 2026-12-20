<?php
/** Validate acquired topology paths in scripts/lib/blockDeviceLeaves.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/TextContainerTestCase.php';
require_once __DIR__.'/../../testing/outputFixture.php';

class BlockDeviceLeavesObservationSafetyTest extends TextContainerTestCase
{
    /** No non-text observation may invoke conversion hooks or consume a stream. */
    public function testNonTextObservationsCannotSelectADevice(): void
    {
        $expected = [];
        foreach (['parent', 'slave', 'real'] as $phase) {
            $expected = array_merge($expected, array_fill(0, 18, $this->refusal($phase)));
        }
        $this->assertSame([$expected, true, false, 0, 0, 0], $this->pmssRunTextContainerRowsFixture(
            $this->fixture(), '/fixture/sys/sda/sda1/partition', <<<'PHP'
    foreach (['parent', 'slave', 'real'] as $phase) {
        foreach (array_merge([null, false, true, 0, 1, -1, 1.5, INF, NAN], $containers) as $value) {
            $rows[] = walkObserve($phase, $value);
        }
    }
PHP
        ));
    }

    /** Inspect every byte before path parsing can discard an affected component. */
    public function testEmptyAndNulContainingPathsRemainIncomplete(): void
    {
        $paths = ['parent' => '/fixture/sys/sda/sda1/partition', 'slave' => '/fixture/sys/dm-0/slaves/sda',
            'real' => '/kernel/sda/sda1'];
        $expected = [];
        foreach ($paths as $phase => $path) {
            $expected = array_merge($expected, array_fill(0, strlen($path) + 2, $this->refusal($phase)));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().'$paths = '.var_export($paths, true).';'.FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ($paths as $phase => $path) {
    foreach (array_merge([''], iterator_to_array(\pmssTestingNulInsertions($path))) as $value) {
        $rows[] = walkObserve($phase, $value);
    }
}
PHP)
        ));
    }

    /** A singleton without the native glob index supplies no partition path. */
    public function testMissingParentIndexStopsBeforeDerivedProbes(): void
    {
        $this->assertSame(array_fill(0, 3, $this->refusal('parent')), $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingCaseRowsSource([-1, 7, 'parent'], <<<'PHP'
    $key = $case;
    $rows[] = walkObserve('parent', [$key => '/fixture/sys/sda/sda1/partition'], true);
PHP)
        ));
    }

    /** Bad members leave both earlier and later valid sibling evidence intact. */
    public function testMalformedSlavePreservesValidSiblingOrder(): void
    {
        $events = array_merge($this->prefix('slave'), $this->leafEvents('sda'), $this->leafEvents('sdb'));
        $this->assertSame(array_fill(0, 6, [['leaves' => ['sda', 'sdb'], 'complete' => false], $events]),
            $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingCaseRowsSource([null, false, 1, [], '', "/fixture/sys/dm-0/slaves/sda\0"], <<<'PHP'
    $value = $case;
    $rows[] = walkObserve('slave', ['/fixture/sys/dm-0/slaves/sda', $value, '/fixture/sys/dm-0/slaves/sdb'], true);
PHP)
        ));
    }

    /** Keep native paths, partition mapping, repeated visits and leaf deduplication. */
    public function testValidObservationsRetainResultsAndProbeOrder(): void
    {
        $this->assertSame([
            [['leaves' => ['sda'], 'complete' => true], array_merge($this->prefix('parent'), $this->leafEvents('sda'))],
            [['leaves' => ['sda'], 'complete' => true], array_merge($this->prefix('real'), [['dir', '/fixture/sys/sda']])],
            [['leaves' => ['sda', 'sdb'], 'complete' => true], array_merge($this->prefix('slave'),
                $this->leafEvents('sda'), $this->leafEvents('sdb'), $this->leafEvents('sda'))],
        ], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode([walkObserve('parent', '/fixture/sys/sda/sda1/partition'),
    walkObserve('real', '/kernel/sda/sda1'),
    walkObserve('slave', ['/fixture/sys/dm-0/slaves/sda', '/fixture/sys/dm-0/slaves/sdb', '/fixture/sys/dm-0/slaves/sda'], true)]);
PHP
        ));
    }

    /** Callback, discovery and canonical-path faults stop traversal with the original throwable. */
    public function testTraversalFaultsStopBeforeLaterProbes(): void
    {
        $expected = [];
        foreach (['parent', 'slave', 'real'] as $phase) {
            $events = array_merge($this->prefix($phase), $phase === 'real'
                ? [['dir', '/fixture/sys/sda']] : $this->leafEvents('sda'));
            $stops = ['visit' => 1, 'dir' => 2, 'glob' => 3, 'file' => $phase === 'real' ? 4 : 7];
            if ($phase === 'real') $stops['real'] = 5;
            foreach ($stops as $stop) $expected = array_merge($expected,
                array_fill(0, 2, [null, true, array_slice($events, 0, $stop)]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['parent' => '/fixture/sys/sda/sda1/partition', 'slave' => '/fixture/sys/dm-0/slaves/sda', 'real' => '/kernel/sda/sda1'] as $phase => $path) {
    $faults = array_fill_keys(['visit', 'dir', 'glob', 'file'], 'topology fault');
    if ($phase === 'real') $faults['real'] = 'canonical path fault';
    $rows = array_merge($rows, \PMSS\Testing\ProcessFixture\operationFaultRows($faults,
        __NAMESPACE__.'\\walkObserve', [$phase, $path]));
}
PHP
        )));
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
        return $this->pmssInputObservationFixture('BlockDeviceLeavesObservationFixture',
            'scripts/lib/blockDeviceLeaves.php', <<<'PHP'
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
PHP
        );
    }
}
