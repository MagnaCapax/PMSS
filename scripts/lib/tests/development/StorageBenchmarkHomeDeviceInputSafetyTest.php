<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';

class StorageBenchmarkHomeDeviceInputSafetyTest extends InputObservationTestCase
{
    /** Pin the shared refusal payload independently of the resolver. */
    private const REFUSED_DEVICE = ['device' => null, 'rota' => null, 'size' => null,
        'mode' => 'home-device', 'ok' => false, 'error' => 'unsafe or unavailable mount device'];

    /** Isolate every observation: no command, sysfs read or real device probe runs. */
    private function fixtureScript(): string
    {
        return $this->pmssObservationLibraryFixture('BenchmarkHomeDeviceInputFixture',
            'scripts/lib/storageBenchmark/homeDeviceInspection.php', "require_once ".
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
        );
    }

    public function testNulRootsAreRefusedBeforeAnyObservation(): void
    {
        $expected = [];
        foreach ([null, '/dev/fixture'] as $mountDevice) {
            $result = array_replace(self::REFUSED_DEVICE, ['device' => $mountDevice]);
            $expected = array_merge($expected, array_fill(0, 6, [$result, []]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixtureScript().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([null, '/dev/fixture'] as $mountDevice) {
    foreach (["\0", "\0/fixture/sys", "/fixture/sys\0", "/fixture/\0sys",
        "/fixture/sys\0suffix", " \0/fixture/sys\0\n"] as $root) {
        $rows[] = $resolve(['/home', $mountDevice, $root]);
    }
}
PHP)));
    }

    public function testNulTargetsAreRefusedBeforeShellQuoting(): void
    {
        $this->assertSame(array_fill(0, 6, [self::REFUSED_DEVICE, []]), $this->pmssRunInlinePhpJson($this->fixtureScript().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (["\0", "\0/home", "/home\0", "/ho\0me", "/home\0suffix", " \0/home\0\n"] as $target) {
    $rows[] = $resolve([$target, null, '/fixture/sys']);
}
PHP)));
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
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixtureScript().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([["/fixture/home's data", null, '/fixture/sys///'],
    ["/unused\0target", '/dev/fixture', '/fixture/sys'],
    ['', '/dev/fixture', ''], ['/home', '/dev/fixture', 'relative/sys'],
    ['-a', '/dev/fixture', '/fixture/sys'], ['--help', '/dev/fixture', '/fixture/sys']] as $args) {
    $rows[] = $resolve($args);
}
PHP)));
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
            $this->pmssRunInlinePhpJson($this->fixtureScript().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['-', '--', '-a', '--all', '--help', '--version', '--output=source', '-t',
    '--type=ext4', '-fixture mount'] as $target) {
    $rows[] = $resolve([$target, null, '/fixture/sys']);
}
PHP)));
    }

    public function testRelativeDiscoveryPathsKeepCommandBytes(): void
    {
        $targets = ['relative mount', './-fixture', './--all', '../-fixture', 'fixture-name'];
        $expected = [];
        foreach ($targets as $target) $expected[] = [true, ['command',
            'df -P '.escapeshellarg($target)." | awk 'NR==2 {print $1}'"]];
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixtureScript().'$targets = '.var_export($targets, true).';'.FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ($targets as $target) {
    [$result, $events] = $resolve([$target, null, '/fixture/sys']);
    $rows[] = [$result['ok'], $events[0]];
}
PHP)));
    }
}
