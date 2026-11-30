<?php
/** Verify blkio directory refusals and source selection without host counter reads. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/resources/v1Blkio.php';

class ResourceBlkioDirectoryInputSafetyTest extends TestCase
{
    public function testUnusableDirectoriesNeverReachEitherCounterReader(): void
    {
        $cases = [];
        foreach (['', "\0", "\0/fixture/blkio/", "/fixture/bl\0kio/", "/fixture/blkio/\0",
            "/fixture/blkio/\0ignored"] as $directory) {
            // A nonzero BFQ result would otherwise short-circuit source selection.
            foreach ([null, ['8:0' => true], []] as $devices) {
                $cases[] = ['directory' => $directory, 'devices' => $devices,
                    'reads' => [['read' => 99, 'write' => 88], ['read' => 77, 'write' => 66]]];
            }
        }
        $this->assertSame(array_fill(0, count($cases), [null, []]), $this->observe($cases));
    }

    public function testValidDirectoriesRetainConcatenationScopeAndSelectionOrder(): void
    {
        $cases = $expected = [];
        $zero = ['read' => 0, 'write' => 0];
        $read = ['read' => 2, 'write' => 0];
        $write = ['read' => 0, 'write' => 3];
        foreach (['/sys/fs/cgroup/blkio/', '/fixture/blkio/', 'relative/', '/', '0', ' '] as $directory) {
            foreach ([null, ['8:0' => true], []] as $devices) {
                foreach ([[$read, $write, $read, 'bfq', 1], [$write, $read, $write, 'bfq', 1],
                    [$zero, $read, $read, 'throttle', 2], [null, $write, $write, 'throttle', 2],
                    [$zero, null, $zero, 'bfq', 2], [$zero, $zero, $zero, 'bfq', 2],
                    [null, $zero, $zero, 'throttle', 2], [null, null, null, null, 2]] as $sample) {
                    [$bfq, $throttle, $values, $source, $reads] = $sample;
                    $cases[] = ['directory' => $directory, 'devices' => $devices, 'reads' => [$bfq, $throttle]];
                    $events = [[$directory.'first', $devices]];
                    if ($reads === 2) $events[] = [$directory.'second', $devices];
                    $expected[] = [$values === null ? null : $values + ['source' => $source], $events];
                }
            }
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    public function testDefaultFilenamesKeepTheirRecursiveCounterPaths(): void
    {
        $this->assertSame([
            [['read' => 1, 'write' => 2, 'source' => 'throttle'], [
                ['/fixture/blkio/blkio.bfq.io_service_bytes_recursive', null],
                ['/fixture/blkio/blkio.throttle.io_service_bytes_recursive', null],
            ]],
        ], $this->observe([['directory' => '/fixture/blkio/', 'defaults' => true,
            'reads' => [null, ['read' => 1, 'write' => 2]]]]));
    }

    /** Intercept scripts/lib/resources/v1Blkio.php reads; export the real selector and guard. */
    private function observe(array $cases): array
    {
        $script = <<<'PHP'
namespace ResourceBlkioDirectoryInputFixture;
function pmssResourceLogReadBlkioReadWrite($path, $devices) {
    $index = count($GLOBALS['events']);
    $GLOBALS['events'][] = [$path, $devices];
    return $GLOBALS['case']['reads'][$index] ?? null;
}
PHP;
        // Only counter acquisition is substituted; the actual selection logic is exercised.
        foreach (['pmssFilesystemPathHasNulByte', 'pmssResourceLogReadBlkioBytesWithSource'] as $function) {
            $script .= \pmssTestingFunctionExport($function, 'ResourceBlkioDirectoryInputFixture');
        }
        $script .= '$cases = '.var_export($cases, true).';';
        $script .= <<<'PHP'
$rows = [];
foreach ($cases as $case) {
    $GLOBALS['case'] = $case;
    $GLOBALS['events'] = [];
    $value = !empty($case['defaults']) ? pmssResourceLogReadBlkioBytesWithSource($case['directory'])
        : pmssResourceLogReadBlkioBytesWithSource($case['directory'], 'first', 'second', $case['devices'] ?? null);
    $rows[] = [$value, $GLOBALS['events']];
}
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }
}
