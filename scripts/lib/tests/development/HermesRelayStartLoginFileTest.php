<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 4).'/etc/skel/bin/pikkumiesHermesUi.php';
require_once dirname(__DIR__, 4).'/etc/skel/bin/pmssHermesRuntime.php';

/**
 * A relay started without the credentials file forwards requests but cannot sign anyone in, and is replaced on the next
 * check. So each place where the account runtimes start the relay (a dashboard that is already up, and a cold start) hands
 * it the file its dashboard reads. The two start functions run here with their surroundings recorded: no process starts.
 */
final class HermesRelayStartLoginFileTest extends TestCase
{
    /** One function of a skeleton runtime file, from its signature to the next top-level comment or the end of the file. */
    private function functionSource(string $file, string $name): string
    {
        $source = $this->pmssReadRepoFile($file);
        $start = strpos($source, 'function '.$name.'(');
        $this->assertTrue($start !== false, $name.' not found in '.$file);
        $end = strpos($source, "\n/**", (int) $start);
        return $end === false ? substr($source, (int) $start) : substr($source, (int) $start, $end - (int) $start);
    }

    /** Run the function in a namespace of stand-ins and return the relay starts it made, as [pid file, socket, port, credentials file]. */
    private function relayStarts(string $function, string $source, array $paths, string $stubs, string $scenario): array
    {
        $script = 'namespace HermesRelayFixture; $GLOBALS["relay"] = []; $GLOBALS["scenario"] = '.var_export($scenario, true).'; $GLOBALS["listenerCalls"] = 0; $paths = '.var_export($paths, true).';'
            .'class RuntimeException extends \RuntimeException {}'
            .'function pmssHermesRelayStart(string $home, string $pidFile, string $socket, int $port, string $credentials = ""): bool { $GLOBALS["relay"][] = [$pidFile, $socket, $port, $credentials]; return true; }'
            .'function pmssHermesRelayCurrent($pidFile, $socket, $credentials): bool { return false; }'
            .'function pmssAgentReservedPort($path) { return 24000; }'
            .'function usleep($microseconds) {} function file_put_contents($path, $data) { return strlen((string) $data); }'
            .$stubs.$source.' $GLOBALS["error"] = null; try { '.$function.'($paths'.($function === 'pmssPikkumiesHermesStart' ? ', "https://node.example.test/user-fixtur01/pikkumies-hermes/"' : '').'); } catch (\Throwable $error) { $GLOBALS["error"] = get_class($error).": ".$error->getMessage(); }'
            .' echo json_encode(["relay" => $GLOBALS["relay"], "error" => $GLOBALS["error"]]);';
        $run = $this->pmssExecInlinePhp('eval('.var_export($script, true).');');
        return $this->pmssDecodeJsonArray($run['output'], $run['output']);
    }

    public function testPikkumiesHermesStartGivesTheRelayTheLoginFile(): void
    {
        $paths = \pmssPikkumiesHermesPaths('/home/fixtur01');
        $source = $this->functionSource('etc/skel/bin/pikkumiesHermesRuntime.php', 'pmssPikkumiesHermesStart');
        $stubs = 'function shell_exec($command) { return "node.example.test\n"; } function is_file($path) { return true; } function is_link($path) { return false; } function is_executable($path) { return true; }'
            .'function pmssPikkumiesHermesCredentials($paths) { return ["dummy-password", "dummy-secret"]; } function pmssPikkumiesHermesSchedule($paths) { return true; }'
            .'function pmssAgentCommandPath($binary) { return "/usr/bin/".$binary; } function pmssPikkumiesHermesEnsure($paths) {} function pmssPikkumiesHermesStop($paths) {} function pmssPikkumiesHermesStopUngated($port) { return false; }'
            .'function pmssPikkumiesHermesReady($paths) { return $GLOBALS["scenario"] === "up"; } function pmssPikkumiesHermesGate($port) { return true; } function pmssPikkumiesHermesCommand($paths, $origin, $port) { return "true"; }'
            .'function exec($command, &$rows = null, &$rc = null) { $rows = ["4242"]; $rc = 0; return "4242"; }'
            // A cold start finds the port free until the dashboard is launched, then listening.
            .'function pmssAgentTcpListenerPid($port) { return $GLOBALS["scenario"] === "cold" && ++$GLOBALS["listenerCalls"] > 2 ? 4242 : null; }';
        foreach (['up', 'cold'] as $scenario) {
            $result = $this->relayStarts('pmssPikkumiesHermesStart', $source, $paths, $stubs, $scenario);
            $this->assertSame(null, $result["error"], $scenario.": ".(string) $result["error"]);
            $this->assertSame([[$paths['relayPid'], $paths['socket'], 24000, $paths['credentials']]], $result['relay'], $scenario);
        }
    }

    public function testNativeHermesStartGivesTheRelayTheLoginFile(): void
    {
        $paths = \pmssHermesPaths('/home/fixtur01');
        $source = $this->functionSource('etc/skel/bin/pmssHermesRuntime.php', 'pmssHermesStart');
        $stubs = 'function is_file($path) { return true; } function is_link($path) { return false; } function is_dir($path) { return true; }'
            .'function pmssHermesPublicUrl($home) { return "https://node.example.test/user-fixtur01/hermes/"; }'
            .'function pmssHermesRunningPid($paths) { return $GLOBALS["scenario"] === "up" ? 4242 : null; }'
            .'function pmssHermesListenerReady($paths, $port) { return false; } function pmssHermesBackendReady($paths, $port) { return true; }'
            .'function pmssHermesStop($paths) {} function pmssAgentTcpListenerRows($port) { return []; } function pmssHermesEnv($paths, $url) { return []; }'
            .'function pmssHermesStartCommand($paths, $url, $port, $log) { return "true"; }'
            .'function memoryStream($text) { $stream = fopen("php://memory", "r+"); fwrite($stream, $text); rewind($stream); return $stream; }'
            .'function proc_open($command, $descriptors, &$pipes, $cwd = null, $environment = null) { $pipes = [memoryStream(""), memoryStream("4242"), memoryStream("")]; return memoryStream(""); }'
            .'function proc_close($process) { return 0; }';
        foreach (['up', 'cold'] as $scenario) {
            $result = $this->relayStarts('pmssHermesStart', $source, $paths, $stubs, $scenario);
            $this->assertSame(null, $result["error"], $scenario.": ".(string) $result["error"]);
            $this->assertSame([[$paths['relayPid'], $paths['socket'], 24000, $paths['env']]], $result['relay'], $scenario);
        }
    }
}
