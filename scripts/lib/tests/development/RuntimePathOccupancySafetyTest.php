<?php
/** Verify conservative runtime path occupancy with intercepted filesystem probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/TextContainerEvidenceTestTrait.php';

class RuntimePathOccupancySafetyTest extends InputObservationTestCase
{
    use TextContainerEvidenceTestTrait;
    /** Unknown existence cannot certify absence or trigger the second probe. */
    public function testMalformedExistenceKeepsThePathOccupied(): void
    {
        $this->assertSame(array_fill(0, 15, [true, [['exists', '/fixture/target']]]),
            $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
foreach (invalidValues() as $value) $rows[] = occupancyObserve($value, false);
PHP
            ));
    }

    /** Missing ordinary entries still require native evidence that no dangling link exists. */
    public function testMalformedSymlinkEvidenceKeepsThePathOccupied(): void
    {
        $this->assertSame(array_fill(0, 15, [true, [['exists', '/fixture/target'], ['link', '/fixture/target']]]),
            $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
foreach (invalidValues() as $value) $rows[] = occupancyObserve(false, $value);
PHP
            ));
    }

    /** Native booleans preserve ordinary files, dangling links, absent paths and exact selectors. */
    public function testNativeBooleansPreserveResultsAndShortCircuitOrder(): void
    {
        $paths = ['/fixture/target', 'relative', '-h', '0', ' path/ ', "tab\tpath"];
        $expected = [];
        foreach ($paths as $path) foreach ([false, true] as $exists) foreach ([false, true] as $link) {
            $events = [['exists', $path]];
            if (!$exists) $events[] = ['link', $path];
            $expected[] = [$exists || $link, $events];
        }
        $this->assertSame($expected, $this->pmssRunObservationRowsFixture($this->fixture(), '$paths = '.var_export($paths, true).';'.<<<'PHP'
foreach ($paths as $path) foreach ([false, true] as $exists) foreach ([false, true] as $link) {
    $rows[] = occupancyObserve($exists, $link, $path);
}
PHP
        ));
    }

    /** Every NUL position and an empty selector stop before either filesystem operation. */
    public function testMalformedPathsRetainFalseWithoutFilesystemAccess(): void
    {
        $this->assertSame(array_fill(0, strlen('/fixture/target') + 2, [false, []]), $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
foreach (array_merge([''], iterator_to_array(\pmssTestingNulInsertions('/fixture/target'))) as $path) {
    $rows[] = occupancyObserve(true, true, $path);
}
PHP
        ));
    }

    /** Objects cannot invoke conversion hooks while supplying occupancy evidence. */
    public function testProbeObjectsAreNotConverted(): void
    {
        $this->assertSame([true, true, 0], $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
$object = \pmssTestingStringableValue('', new \Error('unexpected conversion'));
$rows[] = occupancyObserve($object, false) === [true, [['exists', '/fixture/target']]];
$rows[] = occupancyObserve(false, $object) === [true, [['exists', '/fixture/target'], ['link', '/fixture/target']]];
$rows[] = $object->calls;
PHP
        ));
    }

    /** Probe exceptions and errors still propagate unchanged, before any later operation. */
    public function testProbeFaultsRetainIdentityAndStopLaterProbes(): void
    {
        $this->assertSame([[null, true, 1], [null, true, 1], [null, true, 2], [null, true, 2]],
            $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
foreach (operationFaultRows(['exists' => 'existence fault', 'link' => 'link fault'],
    __NAMESPACE__.'\\occupancyObserve', [false, false]) as [$result, $identity, $events]) {
    $rows[] = [$result, $identity, count($events)];
}
PHP
            ));
    }

    /** Assemble scripts/lib/runtime/filesystem.php beside caller-owned probes; no host path is accessed. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('RuntimePathOccupancyFixture',
            'scripts/lib/runtime/filesystem.php', <<<'PHP'
function file_exists($path) { return observe(['exists', $path], $GLOBALS['exists'], 'exists'); }
function is_link($path) { return observe(['link', $path], $GLOBALS['link'], 'link'); }
function occupancyObserve($exists, $link, $path = '/fixture/target') {
    $GLOBALS['exists'] = $exists; $GLOBALS['link'] = $link;
    return operationObserve(__NAMESPACE__.'\\pmssPathExistsOrLink', [$path]);
}
function invalidValues() {
    return [null, 0, 1, -1, 0.0, 1.0, INF, -INF, NAN, '', '0', '1', [], [false], new \stdClass()];
}
PHP
            , ['observe', 'operationObserve', 'operationFaultRows']);
    }
}
