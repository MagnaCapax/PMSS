<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once __DIR__.'/../../testing/booleanFixture.php';

class NetworkInfoCharacterizationTest extends LibraryFixtureTestCase
{
    public function testCommandProbesRejectMalformedOutputWithoutChangingValidCommands(): void
    {
        // Stub every shell call so malformed names can never reach a real probe.
        $result = $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('NetworkProbeFixture', ['scripts/lib/network/linkSpeed.php', 'scripts/lib/networkInfo.php'], <<<'PHP'
function networkLoadConfig() { return $GLOBALS['config']; }
function file_get_contents($path) { return false; }
function shell_exec($command) { $GLOBALS['commands'][] = $command; return $GLOBALS['raw']; }
$GLOBALS['commands'] = [];
$GLOBALS['config'] = ['interface' => 'fixture0', 'speed' => 1000];
PHP
        ).\pmssTestingJsonReportSource(<<<'PHP'
foreach (['', 'Speed: Unknown!', 'Speed: -1Mb/s', 'Speed: 0Mb/s',
    'Speed: '.PHP_INT_MAX.'0Mb/s', 'Speed: 000'.PHP_INT_MAX.'0Mb/s',
    'Speed: 001000Mb/s', 'Speed: '.PHP_INT_MAX.'Mb/s'] as $raw) {
    $results[] = getDetectedLinkSpeed(' fixture0 ');
}
$before = count($GLOBALS['commands']);
foreach (["\0fixture0", "fixture0\0", "fix\0ture0", " \0fixture0\t", "fixture0\0\n"] as $name) {
    $results[] = getDetectedLinkSpeed($name);
}
$rejectedCalls = count($GLOBALS['commands']) - $before;
$speedCommands = $GLOBALS['commands'];
$GLOBALS['commands'] = $GLOBALS['config'] = [];
$routes = [];
foreach (["\0route9", "route9\0", "rou\0te9", " \0route9\t", "route9\0\n", " \troute9\n"] as $raw) {
    $routes[] = detectPrimaryInterface();
}
PHP, '[\'speeds\' => $results, \'commands\' => $speedCommands,
    \'rejectedCalls\' => $rejectedCalls, \'routes\' => $routes, \'routeCommands\' => $GLOBALS[\'commands\']]', '$results = [];'), ['PMSS_NETWORK_SYS_CLASS_NET_DIR' => null]);
        $this->pmssAssertArraySubsetSame([
            'speeds' => [0, 0, 0, 0, 0, 0, 1000, PHP_INT_MAX, 0, 0, 0, 0, 0], 'rejectedCalls' => 0,
            'commands' => array_fill(0, 8, "/sbin/ethtool 'fixture0' 2>/dev/null"),
            'routes' => ['eth0', 'eth0', 'eth0', 'eth0', 'eth0', 'route9'],
            'routeCommands' => array_fill(0, 6, "/sbin/ip route | awk '/default/ {print \$5; exit}'"),
        ], $result);
    }

    public function testGlobalsStayAlignedWithHelperResults(): void
    {
        // With no network config the globals come from the probes: the default route's interface and that interface's link speed.
        $result = $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('NetworkGlobalsFixture', ['scripts/lib/network/linkSpeed.php', 'scripts/lib/networkInfo.php'], <<<'PHP'
function networkLoadConfig() { return null; }
function file_get_contents($path) { return false; }
function shell_exec($command) { return strpos($command, 'ethtool') !== false ? "Speed: 2500Mb/s\n" : "route9\n"; }
PHP
        ).'echo json_encode(["link" => $link, "linkSpeed" => $linkSpeed, "detect" => detectPrimaryInterface(), "speed" => getLinkSpeed(detectPrimaryInterface())]);',
            ['PMSS_NETWORK_SYS_CLASS_NET_DIR' => null]);

        $this->assertSame(['link' => 'route9', 'linkSpeed' => 2500, 'detect' => 'route9', 'speed' => 2500], $result);
    }
}
