<?php
/** Lock scripts/lib/network/fireqosRender.php bytes and the facade's acquisition order. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/network/fireqos.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

class NetworkFireqosRenderCharacterizationTest extends TestCase
{
    private function render(array $case): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('FireqosRenderFixture', ['observe', 'operationObserve']);
        $script .= <<<'PHP'
$GLOBALS['case'] = json_decode(getenv('PMSS_TEST_FIREQOS_CASE'), true);
function pmssResolvePathFromEnv($key, $default) { return observe(['path', $key, $default], '/fixture/template', 'path'); }
function is_file($path) { return observe(['file', $path], $GLOBALS['case']['exists'], 'file'); }
function file_get_contents($path) { return observe(['read', $path], $GLOBALS['case']['template'], 'read'); }
function networkFireqosUserCaps($config, $users) { return observe(['caps', $config, $users], $GLOBALS['case']['caps'], 'caps'); }
class Localnet {
    public function __toString() { return observe(['localnet'], '192.0.2.0/24', 'localnet'); }
}
PHP;
        $script .= \pmssTestingFunctionExports(['networkBuildFireqosConfig', 'networkFireqosConfigRender'], 'FireqosRenderFixture');
        $script .= <<<'PHP'
$case = $GLOBALS['case'];
$localnets = $case['localnets'] === null ? [new Localnet()] : $case['localnets'];
echo json_encode(operationObserve(__NAMESPACE__.'\\networkBuildFireqosConfig', [$case['config'], ['fixtur01', 'fixtur02'], $localnets]));
PHP;
        return $this->pmssRunInlinePhpJson($script, ['PMSS_TEST_FIREQOS_CASE' => json_encode($case)]);
    }

    public function testFullBytesAndAcquisitionOrder(): void
    {
        $template = "##INTERFACE|##SPEED\r\n##LOCALNETWORK##USERMATCHES##UNMANAGED\n";
        $caps = ['fixtur02' => ['uid' => 1002, 'cap' => null], 'fixtur01' => ['uid' => 1001, 'cap' => 25]];
        $local = "class local commit 10%\n    match dst 192.0.2.0/24\n";
        $users = "      match rawmark 1002\n      match rawmark 1001\n"
            ."    class fixtur02\n      match rawmark 1002\n    class fixtur01 ceil 25Mbit\n      match rawmark 1001\n";
        foreach ([
            [true, $template, [], null, 'eth0|1000'."\r\n".$local.$users."##UNMANAGED\n"],
            [true, $template, ['interface' => '##SPEED', 'speed' => 250], null, '250|250'."\r\n".$local.$users."##UNMANAGED\n"],
            [true, '', [], [], ''],
            [true, false, [], [], "interface eth0\nrate 1000\nclass local commit 10%\n\n".$users."\n"],
            [false, 'ignored', [], [], "interface eth0\nrate 1000\nclass local commit 10%\n\n".$users."\n"],
        ] as [$exists, $text, $config, $localnets, $expected]) {
            $case = ['exists' => $exists, 'template' => $text, 'config' => $config, 'caps' => $caps, 'localnets' => $localnets];
            [$bytes, $trace] = $this->render($case);
            $this->assertSame($expected, $bytes);
            $events = [['path', 'PMSS_FIREQOS_TEMPLATE', '/etc/seedbox/config/template.fireqos'], ['file', '/fixture/template']];
            if ($exists) $events[] = ['read', '/fixture/template'];
            if ($localnets === null) $events[] = ['localnet'];
            $events[] = ['caps', $config, ['fixtur01', 'fixtur02']];
            $this->assertSame($events, $trace);
        }
    }

    public function testEmptyAccountAndLocalnetInputsRetainTheLocalClass(): void
    {
        [$bytes] = $this->render(['exists' => true, 'template' => '##LOCALNETWORK##USERMATCHES',
            'config' => [], 'caps' => [], 'localnets' => []]);
        $this->assertSame("class local commit 10%\n", $bytes);
    }
}
