<?php
/** Verify blkio directory refusals and source selection without host counter reads. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';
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

    public function testUnusableFilenamesRefuseBeforeEitherSourceIsRead(): void
    {
        $cases = [];
        foreach (['', "\0", "\0counter", "cou\0nter", "counter\0", " \0 "] as $file) {
            foreach ([[$file, 'second'], ['first', $file], [$file, $file]] as [$bfq, $throttle]) {
                foreach ([null, ['8:0' => true], []] as $devices) {
                    // Cover both an early BFQ success and a usable throttle fallback.
                    foreach ([['read' => 99, 'write' => 88], null] as $first) {
                        $cases[] = ['directory' => '/fixture/blkio/', 'bfq' => $bfq, 'throttle' => $throttle,
                            'devices' => $devices, 'reads' => [$first, ['read' => 77, 'write' => 66]]];
                    }
                }
            }
        }
        $this->assertSame(array_fill(0, count($cases), [null, []]), $this->observe($cases));
    }

    public function testValidCustomFilenamesRetainBytesAndSourcePrecedence(): void
    {
        $cases = $expected = [];
        $values = ['read' => 2, 'write' => 3];
        foreach ([['first', 'second'], ['0', ' '], ['nested/bytes', '../ops'],
            ['/bytes', '/ops'], [" bytes\t", " ops\t"]] as [$bfq, $throttle]) {
            foreach ([$values, null] as $first) {
                $devices = ['8:0' => true];
                $cases[] = ['directory' => '/fixture/blkio/', 'bfq' => $bfq, 'throttle' => $throttle,
                    'devices' => $devices, 'reads' => [$first, $values]];
                $events = [['/fixture/blkio/'.$bfq, $devices]];
                if ($first === null) $events[] = ['/fixture/blkio/'.$throttle, $devices];
                $expected[] = [$values + ['source' => $first === null ? 'throttle' : 'bfq'], $events];
            }
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    /** Intercept scripts/lib/resources/v1Blkio.php reads; export the real selector and guard. */
    private function observe(array $cases): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('ResourceBlkioDirectoryInputFixture', ['observe']).<<<'PHP'
function pmssResourceLogReadBlkioReadWrite($path, $devices) {
    $index = count($GLOBALS['events']);
    return observe([$path, $devices], $GLOBALS['case']['reads'][$index] ?? null, 'read');
}
PHP;
        // Only counter acquisition is substituted; the actual selection logic is exercised.
        $script .= \pmssTestingFunctionExports(['pmssFilesystemPathHasNulByte', 'pmssResourceLogReadBlkioBytesWithSource'], 'ResourceBlkioDirectoryInputFixture');
        $script .= '$cases = '.var_export($cases, true).';';
        $script .= <<<'PHP'
$rows = [];
foreach ($cases as $case) {
    $GLOBALS['case'] = $case;
    $GLOBALS['events'] = [];
    $value = !empty($case['defaults']) ? pmssResourceLogReadBlkioBytesWithSource($case['directory'])
        : pmssResourceLogReadBlkioBytesWithSource($case['directory'], $case['bfq'] ?? 'first', $case['throttle'] ?? 'second', $case['devices'] ?? null);
    $rows[] = [$value, $GLOBALS['events']];
}
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }
}
