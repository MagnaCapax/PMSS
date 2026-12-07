<?php
/** Verify raw device discovery in scripts/lib/cgroup/readIopsStorage.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class CgroupDeviceObservationSafetyTest extends TestCase
{
    /** Corrupt targets must stop before command lookup, execution or topology discovery. */
    public function testNulPathsAreRejectedBeforeDiscovery(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (\pmssTestingNulInsertions('/home') as $path) {
    foreach ([null, static function () { throw new \RuntimeException('unexpected runner'); }] as $runner) {
        $rows[] = operationObserve(__NAMESPACE__.'\\pmssCgroupPolicyMountSourceResolve', [$path, $runner]);
    }
}
foreach (\pmssTestingNulInsertions('/dev/sda') as $source) {
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssCgroupPolicyMountBfqActive', ['/home', $source, '/fixture/sys']);
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_merge(array_fill(0, 12, ['', []]), array_fill(0, 9, [null, []])),
            $this->pmssRunInlinePhpJson($script));
    }

    /** Both native acquisition and injected callbacks require text without conversion hooks. */
    public function testNonTextObservationsKeepUnavailableResults(): void
    {
        $script = $this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('8:0', static function ($containers) {
    $rows = [];
    foreach (array_merge([null, false, true, 0, 1, 1.0, INF, NAN], array_values($containers)) as $raw) {
        $GLOBALS['raw'] = $raw;
        $results = [];
        foreach ([false, true] as $injected) {
            $results[] = operationObserve(__NAMESPACE__.'\\pmssCgroupPolicyMountSourceResolve',
                ['/home', $injected ? __NAMESPACE__.'\\runner' : null]);
            $results[] = operationObserve(__NAMESPACE__.'\\pmssCgroupPolicyDeviceMajorMinorResolve',
                ['/dev/sda', $injected ? __NAMESPACE__.'\\reader' : null, __NAMESPACE__.'\\glob']);
        }
        $rows[] = $results;
    }
    return $rows;
}));
PHP;
        $expected = [];
        foreach ([false, true] as $injected) {
            $expected[] = ['', $this->events($injected, false)];
            $expected[] = [null, $this->events($injected, true)];
        }
        $this->assertSame([array_fill(0, 17, $expected), true, false, 0, 0, 0],
            $this->pmssRunInlinePhpJson($script));
    }

    /** Pin every NUL position alongside normal whitespace and failed/empty read fallbacks. */
    public function testTextObservationsRetainNormalizationAndRejectNuls(): void
    {
        $cases = [];
        foreach ([false => '/dev/sda', true => '8:0'] as $number => $text) {
            $cases[] = [(bool) $number, $text, $text];
            $cases[] = [(bool) $number, " \t".$text."\r\n", $text];
            $cases[] = [(bool) $number, '', $number ? null : ''];
            foreach (range(0, strlen($text)) as $offset) {
                $cases[] = [(bool) $number, substr($text, 0, $offset)."\0".substr($text, $offset), $number ? null : ''];
            }
        }
        $script = $this->fixture().'$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as [$number, $raw]) {
    $GLOBALS['raw'] = $raw;
    foreach ([false, true] as $injected) {
        $rows[] = $number
            ? operationObserve(__NAMESPACE__.'\\pmssCgroupPolicyDeviceMajorMinorResolve',
                ['/dev/sda', $injected ? __NAMESPACE__.'\\reader' : null, __NAMESPACE__.'\\glob'])
            : operationObserve(__NAMESPACE__.'\\pmssCgroupPolicyMountSourceResolve',
                ['/home', $injected ? __NAMESPACE__.'\\runner' : null]);
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($cases as [$number, , $result]) {
            foreach ([false, true] as $injected) $expected[] = [$result, $this->events($injected, $number)];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Whitespace-only changes to mount paths and explicit sources retain discovery behavior. */
    public function testValidPathsKeepCommandQuotingAndTopologyArguments(): void
    {
        $script = $this->fixture().<<<'PHP'
$GLOBALS['raw'] = " /dev/sda\n";
$rows = [operationObserve(__NAMESPACE__.'\\pmssCgroupPolicyMountSourceResolve', [" \t/mnt/fixture disk\r\n", __NAMESPACE__.'\\runner'])];
foreach (['/dev/sda', " \t/dev/sda\r\n", 'sda'] as $source) {
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssCgroupPolicyMountBfqActive', ['/home', $source, '/fixture/sys']);
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_merge([['/dev/sda', [['runner', "findmnt -no SOURCE '/mnt/fixture disk' 2>/dev/null"]]]],
            array_fill(0, 3, [false, [['topology', 'sda', '/fixture/sys']]])), $this->pmssRunInlinePhpJson($script));
    }

    /** Expected commands and sysfs paths are independent of observed return values. */
    private function events(bool $injected, bool $number): array
    {
        if ($number) return [['glob', '/sys/block/*/sda/partition'], [$injected ? 'reader' : 'read', '/sys/block/sda/dev']];
        return $injected ? [['runner', 'findmnt -no SOURCE /home 2>/dev/null']]
            : [['lookup', 'findmnt'], ['shell', "'/fixture/findmnt' -no SOURCE /home 2>/dev/null"]];
    }

    /** Intercept all commands, filesystem reads and topology walks, including default callbacks. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('CgroupDeviceObservationFixture', ['observe', 'operationObserve'])
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function pmssCommandPath($name) { return observe(['lookup', $name], '/fixture/findmnt', 'lookup'); }
function shell_exec($command) { return observe(['shell', $command], $GLOBALS['raw'], 'shell'); }
function runner($command) { return observe(['runner', $command], $GLOBALS['raw'], 'runner'); }
function file_get_contents($path) { return observe(['read', $path], $GLOBALS['raw'], 'read'); }
function reader($path) { return observe(['reader', $path], $GLOBALS['raw'], 'reader'); }
function glob($pattern) { return observe(['glob', $pattern], [], 'glob'); }
function pmssBlockDeviceLeaves($device, $root, $globber) {
    return observe(['topology', $device, $root], ['leaves' => [], 'complete' => true], 'topology');
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/cgroup/readIopsStorage.php', 'CgroupDeviceObservationFixture');
    }
}
