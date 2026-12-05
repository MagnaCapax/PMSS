<?php
/** Verify block-device topology input guards without probing the host filesystem. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

class BlockDeviceLeavesInputSafetyTest extends TestCase
{
    /** Intercept filesystem operations and both callbacks in the topology walker. */
    private function walk(array $cases): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('BlockDeviceLeavesInputFixture', ['observe', 'operationObserve']).<<<'PHP'
function is_dir($path) {
    return observe(['is_dir', $path], $GLOBALS['mode'] !== 'missing', 'is_dir');
}
function is_file($path) {
    return observe(['is_file', $path], false, 'is_file');
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/blockDeviceLeaves.php', 'BlockDeviceLeavesInputFixture');
        $script .= '$cases = '.var_export($cases, true).';'.<<<'PHP'
$globber = static function ($pattern) {
    return observe(['glob', $pattern], $GLOBALS['mode'] === 'failed' ? false : [], 'glob');
};
$visit = static function ($name) { observe(['visit', $name], null, 'visit'); };
$rows = [];
foreach ($cases as $case) {
    [$root, $device, $GLOBALS['mode']] = $case + [1 => 'sda', 2 => 'leaf'];
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssBlockDeviceLeaves', [$device, $root, $globber, $visit]);
}
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }

    public function testMalformedRootsStopBeforeProbesAndCallbacks(): void
    {
        $cases = array_chunk(['', "\0", "\0/fixture/sys/block", "/fixture/sys/\0block", "/fixture/sys/block\0"], 1);
        $this->assertSame(array_fill(0, count($cases), [['leaves' => [], 'complete' => false], []]), $this->walk($cases));
    }

    public function testValidRootsKeepLiteralPathBytesAndProbeOrder(): void
    {
        // Relative roots and whitespace remain supported; this guard does not normalize paths.
        $cases = $expected = [];
        foreach (['/fixture/sys/block', 'fixture/sys/block', '0', '/fixture/sys block', '/fixture/sys/block/'] as $root) {
            $cases[] = [$root];
            $path = $root.'/sda';
            $expected[] = [['leaves' => ['sda'], 'complete' => true], [
                ['visit', 'sda'], ['is_dir', $path], ['glob', $path.'/slaves/*'], ['is_file', $path.'/partition'],
            ]];
        }
        $this->assertSame($expected, $this->walk($cases));
    }

    public function testMalformedDevicesKeepTheirExistingEarlyRefusal(): void
    {
        $cases = [];
        foreach (['', '.', '..', 'disk/name', "disk\nname", "sda\0"] as $device) $cases[] = ['/fixture/sys/block', $device];
        $this->assertSame(array_fill(0, count($cases), [['leaves' => [], 'complete' => false], []]), $this->walk($cases));
    }

    public function testFailedAndMissingTopologyRemainIncomplete(): void
    {
        $cases = $expected = [];
        foreach (['failed' => '/slaves/*', 'missing' => ''] as $mode => $suffix) {
            $cases[] = ['/fixture/sys/block', 'sda', $mode];
            $pattern = $mode === 'missing' ? '/fixture/sys/block/*/sda/partition' : '/fixture/sys/block/sda'.$suffix;
            $expected[] = [['leaves' => [], 'complete' => false], [
                ['visit', 'sda'], ['is_dir', '/fixture/sys/block/sda'], ['glob', $pattern],
            ]];
        }
        $this->assertSame($expected, $this->walk($cases));
    }
}
