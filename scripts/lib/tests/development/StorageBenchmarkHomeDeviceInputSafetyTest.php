<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

class StorageBenchmarkHomeDeviceInputSafetyTest extends TestCase
{
    /** Pin the shared refusal payload independently of the resolver. */
    private const REFUSED_DEVICE = ['device' => null, 'rota' => null, 'size' => null,
        'mode' => 'home-device', 'ok' => false, 'error' => 'unsafe or unavailable mount device'];

    /** Isolate every observation: no command, sysfs read or real device probe runs. */
    private function fixtureScript(): string
    {
        return \PMSS\Testing\ProcessFixture\source('BenchmarkHomeDeviceInputFixture', ['observe', 'operationObserve'])."require_once ".
            var_export($this->pmssRepoPath('scripts/lib/storageBenchmark.php'), true).";\n".<<<'PHP'
function storageBenchmarkCommandFieldRead($command) {
    return observe(['command', $command], '/dev/fixture', 'command');
}
function file_get_contents($path) { return observe(['read', $path], "1\n", 'read'); }
function is_dir($path) { return observe(['directory', $path], false, 'directory'); }
$deviceCheck = static function ($path) { return observe(['device', $path], true, 'device'); };
$canonicalPath = static function ($path) { return observe(['canonical', $path], $path, 'canonical'); };
$sizeRead = static function ($path) { return observe(['size', $path], 4096, 'size'); };
// Every case supplies the same intercepted callbacks after its three path arguments.
$resolve = static function (array $arguments) use ($deviceCheck, $canonicalPath, $sizeRead) {
    return operationObserve(__NAMESPACE__.'\\storageBenchmarkHomeDeviceResolve',
        array_merge($arguments, [$deviceCheck, $canonicalPath, $sizeRead]));
};
PHP
            .$this->pmssInlinePhpLibraryInNamespace(
            'scripts/lib/storageBenchmark/homeDeviceInspection.php', 'BenchmarkHomeDeviceInputFixture');
    }

    public function testNulRootsAreRefusedBeforeAnyObservation(): void
    {
        $expected = [];
        foreach ([null, '/dev/fixture'] as $mountDevice) {
            $result = array_replace(self::REFUSED_DEVICE, ['device' => $mountDevice]);
            $expected = array_merge($expected, array_fill(0, 6, [$result, []]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixtureScript().<<<'PHP'
$cases = [];
foreach ([null, '/dev/fixture'] as $mountDevice) {
    foreach (["\0", "\0/fixture/sys", "/fixture/sys\0", "/fixture/\0sys",
        "/fixture/sys\0suffix", " \0/fixture/sys\0\n"] as $root) {
        $cases[] = $resolve(['/home', $mountDevice, $root]);
    }
}
echo json_encode($cases);
PHP));
    }

    public function testNulTargetsAreRefusedBeforeShellQuoting(): void
    {
        $this->assertSame(array_fill(0, 6, [self::REFUSED_DEVICE, []]), $this->pmssRunInlinePhpJson($this->fixtureScript().<<<'PHP'
$cases = [];
foreach (["\0", "\0/home", "/home\0", "/ho\0me", "/home\0suffix", " \0/home\0\n"] as $target) {
    $cases[] = $resolve([$target, null, '/fixture/sys']);
}
echo json_encode($cases);
PHP));
    }

    public function testValidPathsKeepProbeOrderAndExplicitDeviceIgnoresTarget(): void
    {
        $result = ['device' => '/dev/fixture', 'rota' => 1, 'size' => 4096,
            'mode' => 'home-device', 'ok' => true];
        $expected = [];
        foreach (['/fixture/sys', '/fixture/sys', '', 'relative/sys', '/fixture/sys', '/fixture/sys'] as $index => $root) {
            $events = [['device', '/dev/fixture'], ['canonical', '/dev/fixture'], ['size', '/dev/fixture'],
                ['read', $root.'/fixture/queue/rotational'], ['directory', $root.'/fixture/md']];
            if ($index === 0) {
                array_unshift($events, ['command', "df -P '/fixture/home'\\''s data' | awk 'NR==2 {print $1}'"]);
            }
            $expected[] = [$result, $events];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixtureScript().<<<'PHP'
$cases = [];
foreach ([["/fixture/home's data", null, '/fixture/sys///'],
    ["/unused\0target", '/dev/fixture', '/fixture/sys'],
    ['', '/dev/fixture', ''], ['/home', '/dev/fixture', 'relative/sys'],
    ['-a', '/dev/fixture', '/fixture/sys'], ['--help', '/dev/fixture', '/fixture/sys']] as $args) {
    $cases[] = $resolve($args);
}
echo json_encode($cases);
PHP));
    }

    public function testEmptyDiscoveryTargetCannotLaunchDf(): void
    {
        $this->assertSame([self::REFUSED_DEVICE, []],
            $this->pmssRunInlinePhpJson($this->fixtureScript().<<<'PHP'
echo json_encode($resolve(['', null, '/fixture/sys']));
PHP));
    }

    public function testOptionShapedDiscoveryTargetsCannotLaunchDf(): void
    {
        $this->assertSame(array_fill(0, 10, [self::REFUSED_DEVICE, []]),
            $this->pmssRunInlinePhpJson($this->fixtureScript().<<<'PHP'
$cases = [];
foreach (['-', '--', '-a', '--all', '--help', '--version', '--output=source', '-t',
    '--type=ext4', '-fixture mount'] as $target) {
    $cases[] = $resolve([$target, null, '/fixture/sys']);
}
echo json_encode($cases);
PHP));
    }

    public function testRelativeDiscoveryPathsKeepCommandBytes(): void
    {
        $targets = ['relative mount', './-fixture', './--all', '../-fixture', 'fixture-name'];
        $expected = [];
        foreach ($targets as $target) $expected[] = [true, ['command',
            'df -P '.escapeshellarg($target)." | awk 'NR==2 {print $1}'"]];
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixtureScript().'$targets = '.var_export($targets, true).';'.<<<'PHP'
$cases = [];
foreach ($targets as $target) {
    [$result, $events] = $resolve([$target, null, '/fixture/sys']);
    $cases[] = [$result['ok'], $events[0]];
}
echo json_encode($cases);
PHP));
    }
}
