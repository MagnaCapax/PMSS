<?php
/** Verify complete discovery scopes in scripts/lib/blockDeviceLeaves.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class BlockDeviceLeavesDiscoveryScopeSafetyTest extends TestCase
{
    /** A disk name extracted from an unrelated path must never be visited. */
    public function testPartitionPathsMustMatchTheWholeLookup(): void
    {
        $paths = [
            '/other/sys/sda/sda1/partition', 'fixture/sys/sda/sda1/partition',
            '/fixture/sys/sda/sdb1/partition', '/fixture/sys/sda/sda1/dev',
            '/fixture/sys/sda/sda1/partition/extra', '/fixture/sys/sda/extra/sda1/partition',
            '/fixture/sys//sda/sda1/partition', '/fixture/sys/sda//sda1/partition',
            '/fixture/sys/sda/sda1/partition/', '/fixture/sys/sda/../sda1/partition',
            '/fixture/sys/./sda1/partition', '/fixture/sys/../sda1/partition',
            '/fixture/sys/sd*/sda1/partition', '/fixture/sys/sd a/sda1/partition',
            "\n/fixture/sys/sda/sda1/partition", "/fixture/sys/sda/sda1/partition\n",
        ];
        $this->assertSame(array_fill(0, count($paths), [['leaves' => [], 'complete' => false],
            $this->prefix('parent', '/fixture/sys')]), $this->walk('parent', $paths));
    }

    /** Invalid entries cannot discard valid siblings or authorize extra probes. */
    public function testSlavePathsMustBelongToTheCurrentNode(): void
    {
        $paths = [
            '/other/sys/top0/slaves/sda', '/fixture/sys/other0/slaves/sda',
            'fixture/sys/top0/slaves/sda', '/fixture/sys/top0/sda',
            '/fixture/sys/top0/slaves/nested/sda', '/fixture/sys/top0/slaves/sda/',
            '/fixture/sys/top0/slaves//sda', '/fixture/sys/top0//slaves/sda',
            '/fixture/sys/top0/slaves/../sda', '/fixture/sys/top0/slaves/.',
            '/fixture/sys/top0/slaves/..', '/fixture/sys/top0/slaves/sd*',
            "\n/fixture/sys/top0/slaves/sda", "/fixture/sys/top0/slaves/sda\n",
        ];
        $events = array_merge($this->prefix('slave', '/fixture/sys'),
            $this->leaf('left0', '/fixture/sys'), $this->leaf('right0', '/fixture/sys'));
        $this->assertSame(array_fill(0, count($paths), [['leaves' => ['left0', 'right0'], 'complete' => false],
            $events]), $this->walk('slave', $paths));
    }

    /** Preserve literal roots, supported disk punctuation and successful probe order. */
    public function testValidPathsKeepTheirDevicesAndProbeOrder(): void
    {
        foreach (['/fixture/sys', 'fixture/sys', '/fixture/sys/', '/fixture/sys space', '0'] as $root) {
            foreach (['parent', 'slave'] as $phase) {
                $paths = $expected = [];
                foreach (['sda', 'nvme0n1', 'md0', 'dm-0', 'disk_0', 'disk.0', '.disk', 'disk+0'] as $name) {
                    $paths[] = $root.($phase === 'parent' ? '/'.$name.'/sda1/partition' : '/top0/slaves/'.$name);
                    $events = $this->prefix($phase, $root);
                    if ($phase === 'slave') $events = array_merge($events, $this->leaf('left0', $root));
                    $events = array_merge($events, $this->leaf($name, $root));
                    if ($phase === 'slave') $events = array_merge($events, $this->leaf('right0', $root));
                    $expected[] = [['leaves' => $phase === 'parent' ? [$name] : ['left0', $name, 'right0'],
                        'complete' => true], $events];
                }
                $this->assertSame($expected, $this->walk($phase, $paths, $root));
            }
        }
    }

    /** Discovery ends before any derived-device operations on refusal. */
    private function prefix(string $phase, string $root): array
    {
        $name = $phase === 'parent' ? 'sda1' : 'top0';
        return [['visit', $name], ['dir', $root.'/'.$name],
            ['glob', $phase === 'parent' ? $root.'/*/sda1/partition' : $root.'/top0/slaves/*']];
    }

    private function leaf(string $name, string $root): array
    {
        return [['visit', $name], ['dir', $root.'/'.$name], ['glob', $root.'/'.$name.'/slaves/*'],
            ['file', $root.'/'.$name.'/partition']];
    }

    /** Intercept all filesystem calls and record the caller's globber and visits. */
    private function walk(string $phase, array $paths, string $root = '/fixture/sys'): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('BlockDeviceLeavesScopeFixture', ['observe', 'operationObserve']).<<<'PHP'
function is_dir($path) {
    return observe(['dir', $path], !($GLOBALS['phase'] === 'parent' && $path === $GLOBALS['root'].'/sda1'), 'dir');
}
function is_file($path) { return observe(['file', $path], false, 'file'); }
function realpath($path) { throw new \RuntimeException('Unexpected canonical probe'); }
function glob($pattern) {
    $root = $GLOBALS['root'];
    $paths = $GLOBALS['phase'] === 'parent' ? [$GLOBALS['value']]
        : [$root.'/top0/slaves/left0', $GLOBALS['value'], $root.'/top0/slaves/right0'];
    return observe(['glob', $pattern], $pattern === $root.'/*/sda1/partition'
        || $pattern === $root.'/top0/slaves/*' ? $paths : [], 'glob');
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/blockDeviceLeaves.php', 'BlockDeviceLeavesScopeFixture');
        $script .= '$phase = '.var_export($phase, true).'; $root = '.var_export($root, true)
            .'; $paths = '.var_export($paths, true).';'.<<<'PHP'
$rows = [];
foreach ($paths as $value) {
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssBlockDeviceLeaves', [$phase === 'parent' ? 'sda1' : 'top0',
        $root, __NAMESPACE__.'\\glob', static function ($name) { observe(['visit', $name], null, 'visit'); }]);
}
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }
}
