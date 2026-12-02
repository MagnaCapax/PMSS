<?php
/** Verify home-device topology root refusals and cache isolation without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

class ResourceHomeDeviceRootInputSafetyTest extends TestCase
{
    public function testUnusableRootsCannotReachMountOrTopologyProbes(): void
    {
        $cases = [];
        foreach (['', "\0", "\0/fixture/block", "/fixture/bl\0ock", "/fixture/block\0",
            "/fixture/block\0ignored"] as $root) {
            foreach ([false, true] as $runner) $cases[] = ['root' => $root, 'runner' => $runner];
        }
        $this->assertSame(array_fill(0, count($cases), [null, []]), $this->observe($cases));
    }

    public function testValidRootsRetainPathsRunnerAndDeviceKeys(): void
    {
        $cases = $expected = [];
        foreach (['/sys/class/block', '/fixture/block', '/fixture/block///', 'relative', '/', '///', '0', ' '] as $root) {
            foreach ([false, true] as $runner) {
                $cases[] = ['root' => $root, 'runner' => $runner];
                $expected[] = [$this->keys(), $this->events(rtrim($root, '/'), $runner)];
            }
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    public function testInvalidAndInjectedRootsDoNotSeedOrReplaceDefaultCache(): void
    {
        // One child owns one fresh static cache; invalid requests remain refused after caching.
        $this->assertSame([
            [null, []],
            [$this->keys(), $this->events('/fixture/block', false)],
            [$this->keys(), $this->events('/sys/class/block', false)],
            [null, []],
            [null, []],
            [$this->keys(), []],
        ], $this->observe([
            ['root' => ''], ['root' => '/fixture/block'], ['default' => true],
            ['root' => ''], ['root' => "/sys/class/block\0"], ['root' => '/sys/class/block'],
        ]));
    }

    private function keys(): array
    {
        return ['9:1' => true, '8:0' => true];
    }

    /** Expected mount, topology and device-key read order for a complete observation. */
    private function events(string $root, bool $runner): array
    {
        return [['mount', '/home', $runner], ['topology', 'md1', $root],
            ['read', $root.'/md1/dev'], ['read', $root.'/sda/dev']];
    }

    /** Load scripts/lib/resources/v1Devices.php behind intercepted boundary operations. */
    private function observe(array $cases): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('ResourceHomeDeviceRootInputFixture', ['observe']).<<<'PHP'
function pmssCgroupPolicyMountSourceResolve($mount, $runner) {
    return observe(['mount', $mount, $runner !== null], '/dev/md1', 'mount');
}
function pmssBlockDeviceLeaves($device, $root, $globber) {
    return observe(['topology', $device, $root], ['complete' => true, 'leaves' => ['sda']], 'topology');
}
function pmssReadRegularFileContents($path) {
    return observe(['read', $path], basename(dirname($path)) === 'md1' ? "009:001\n" : "008:000\n", 'read');
}
PHP;
        // Real normalization and guard code run; no mount or sysfs operation reaches the host.
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/resources/v1Devices.php', 'ResourceHomeDeviceRootInputFixture');
        $script .= '$cases = '.var_export($cases, true).';';
        $script .= <<<'PHP'
$rows = [];
foreach ($cases as $case) {
    $GLOBALS['events'] = [];
    $runner = empty($case['runner']) ? null : static function () { return '/dev/md1'; };
    $value = !empty($case['default']) ? pmssResourceLogHomeDeviceKeys()
        : pmssResourceLogHomeDeviceKeys($runner, $case['root']);
    $rows[] = [$value, $GLOBALS['events']];
}
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }
}
