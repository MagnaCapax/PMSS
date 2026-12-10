<?php
/** Verify native stat modes in the operator and customer-local regular-file predicates and readers. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once __DIR__.'/../../runtime/filesystem.php';
require_once dirname(__DIR__, 4).'/etc/skel/bin/pmssSupport/localRead.php';

class RegularFileStatModeSafetyTest extends TestCase
{
    public function testMalformedModesAndSnapshotsRefuseWithoutConversion(): void
    {
        $script = <<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('33152', static function ($containers) use ($predicate) {
    $modes = $snapshots = [];
    // Test malformed fields and whole observations without invoking conversion hooks.
    foreach (invalidModes($containers) as $value) {
        $modes[] = $predicate(['mode' => $value, 'nlink' => 1]);
        $snapshots[] = $predicate($value);
    }
    return [$modes, $snapshots, $predicate(['nlink' => 1]), $predicate(['mode' => 0100600])];
}));
PHP;
        $this->assertCopiesSame([[array_fill(0, 23, false), array_fill(0, 23, false), false, false],
            true, false, 0, 0, 0], $script);
    }

    public function testNativeModesPreserveFileTypesPermissionsAndStrictLinkCounts(): void
    {
        // All integer modes retain their existing mask semantics, including signed high bits.
        $cases = [[0100000, true], [0100600, true], [0100644, true], [0107777, true],
            [PHP_INT_MIN | 0100600, true], [0040755, false], [0120777, false], [0010600, false],
            [0020600, false], [0060600, false], [0140600, false], [0, false],
            [PHP_INT_MIN, false], [PHP_INT_MAX, false]];
        $script = '$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as [$mode]) {
    // Only the native integer one can establish the existing single-link policy.
    foreach ([1, 0, 2, -1, null, false, true, 1.0, '1', [], [1]] as $links) {
        $rows[] = $predicate(['mode' => $mode, 'nlink' => $links]);
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($cases as [, $regular]) $expected = array_merge($expected, [$regular], array_fill(0, 10, false));
        $this->assertCopiesSame($expected, $script);
    }

    public function testReadersRefuseBeforeAcquisitionOrCloseRejectedOpenedMetadata(): void
    {
        $script = <<<'PHP'
$refused = \pmssTestingTextContainerCapture('33152', static function ($containers) use ($reader) {
    $rows = [];
    foreach (invalidModes($containers) as $mode) {
        // Path refusal must not open; opened-inode refusal must close without reading.
        foreach ([false, true] as $atOpen) $rows[] = readObserve($reader, $mode, $atOpen);
    }
    return $rows;
});
echo json_encode([$refused, readObserve($reader, 0100600, false)]);
PHP;
        $pair = [[null, null, ['stat'], 0, true], [null, null, ['stat', 'open', 'close'], 0, true]];
        $this->assertCopiesSame([[array_merge(...array_fill(0, 23, $pair)), true, false, 0, 0, 0],
            ['data', ['mode' => 0100600, 'nlink' => 1, 'size' => 4, 'uid' => 17],
                ['stat', 'open', 'read', 'close'], 0, true]], $script);
    }

    /** Independently delivered copies receive the same input matrix and assertions. */
    private function assertCopiesSame(array $expected, string $script): void
    {
        foreach (['pmss', 'pmssSupportLocal'] as $prefix) {
            // Intercept acquisition and cleanup beside the shared assertions for both copies.
            $namespace = 'RegularFileStatModeFixture';
            $fixture = \PMSS\Testing\ProcessFixture\source($namespace, ['observe'])
                .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'
                .'$predicate = '.var_export($namespace.'\\'.$prefix.'UserFileStatIsSingleRegular', true).';'
                .'$reader = '.var_export($namespace.'\\'.$prefix.'RegularFileRead', true).';';
            $fixture .= str_replace('@prefix@', $prefix, <<<'PHP'
function invalidModes($containers) {
    return array_merge([null, false, true, 0.0, 33152.0, 1.5, INF, -INF, NAN, '',
        '33152', '0100600', "33152\0", '33152suffix'], array_values($containers));
}
function clearstatcache($clear, $path) {}
function lstat($path) { return observe('stat', $GLOBALS['entry']); }
function @prefix@RegularFileOpenVerified($path, $entry, &$opened) {
    observe('open');
    $opened = $GLOBALS['opened'];
    return $GLOBALS['handles'][] = \pmssTestingMemoryStreamCreate('data');
}
function stream_get_contents($handle, $length) { observe('read'); return \stream_get_contents($handle, $length); }
function fclose($handle) { return \pmssTestingMemoryStreamClose($handle, $GLOBALS['events'], null, true, 'close'); }
function readObserve($reader, $mode, $atOpen) {
    $stat = ['mode' => 0100600, 'nlink' => 1, 'size' => 4, 'uid' => 17];
    $GLOBALS['entry'] = $GLOBALS['opened'] = $stat;
    $GLOBALS[$atOpen ? 'opened' : 'entry']['mode'] = $mode;
    $GLOBALS['events'] = $GLOBALS['handles'] = [];
    $metadata = ['stale' => true];
    // Observe live handles before fixture cleanup can hide a reader leak.
    [$value, $caught, $live] = \pmssTestingStreamOperationCapture($reader, $GLOBALS['handles'],
        ['/fixture/record', null, 16, &$metadata]);
    return [$value, $metadata, $GLOBALS['events'], $live, $caught === null];
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP
            );
            // The operator reader's cleanup also needs its live-stream predicate in the isolated child.
            $fixture .= \pmssTestingFunctionExports(['pmssStreamHandleIsOpen', $prefix.'UserFileStatIsSingleRegular',
                $prefix.'FilesystemPathHasNulByte', $prefix.'RegularFileRead'], $namespace);
            $this->assertSame($expected, $this->pmssRunInlinePhpJson($fixture.$script), $prefix);
        }
    }
}
