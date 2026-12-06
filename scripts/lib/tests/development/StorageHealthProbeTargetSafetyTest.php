<?php
/** Verify SMART/NVMe target refusal and command forwarding without device or process access. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once __DIR__.'/../../testing/inputFixture.php';
require_once dirname(__DIR__, 2).'/storageHealth.php';

class StorageHealthProbeTargetSafetyTest extends TestCase
{
    public function testEmptyAndNulTargetsCannotReachFilesystemOrProbeAcquisition(): void
    {
        // Readability is stubbed true so the guard must reject raw bytes itself.
        $paths = array_merge(iterator_to_array(\pmssTestingNulInsertions('/dev/nvme0n1')),
            ['', "\0", "/dev/nvme0n1\0ignored", " \0/dev/nvme0n1\0 "]);
        foreach (['smart', 'nvme'] as $backend) {
            $expected = [];
            foreach ($paths as $path) $expected[] = [$this->unavailable($backend, $path), []];
            $this->assertSame($expected, $this->observe($backend, $paths));
        }
    }

    public function testOptionShapedTargetsCannotReachProbeAcquisition(): void
    {
        // Readability is stubbed true: even an existing relative file must not supply options.
        $paths = ['-', '--', '--help', '--version', '-nvme', '--nvme=fixture',
            '-d/nvme0n1', '-nvme file', "--nvme'quote", '--nvme;literal'];
        foreach (['smart', 'nvme'] as $backend) {
            $expected = [];
            foreach ($paths as $path) $expected[] = [$this->unavailable($backend, $path), []];
            $this->assertSame($expected, $this->observe($backend, $paths));
        }
    }

    public function testOrdinaryTargetsKeepCommandBytesTimeoutAndPayload(): void
    {
        // Explicit path prefixes keep dash-named files usable without changing command grammar.
        $paths = ['/dev/nvme0n1', 'relative/nvme data', './-nvme0n1', './--nvme',
            '../-nvme', 'nvme0n1', "/dev/nvme'quote", ' /dev/nvme0n1 '];
        foreach (['smart', 'nvme'] as $backend) {
            $expected = [];
            foreach ($paths as $path) {
                $disk = ['path' => $path, 'kname' => 'nvme0n1'];
                $events = $backend === 'smart' ? [['readable', $path]] : [];
                $events[] = ['lookup', $backend === 'smart' ? 'smartctl' : 'nvme'];
                $command = $backend === 'smart'
                    ? 'smartctl -n standby -H -A -i '.escapeshellarg($path)
                    : 'nvme smart-log '.escapeshellarg($path).' 2>/dev/null';
                $events[] = ['probe', $backend, 'nvme0n1', $command];
                $events[] = ['capture', 'locked '.$command, $backend === 'smart' ? 25 : 20];
                // Leave parsing real so the boundary guard cannot alter successful snapshot fields.
                $entry = $backend === 'smart'
                    ? \pmssStorageHealthParseSmartctlOutput("SMART Health Status: PASSED\n\n", $disk, null, 'fixture')
                    : \pmssStorageHealthParseNvmeOutput("temperature : 42 C\n", $disk, null, 'fixture');
                $expected[] = [$entry, $events];
            }
            $this->assertSame($expected, $this->observe($backend, $paths));
        }
    }

    public function testUnavailableDevicesAndCommandsKeepExistingFallbacks(): void
    {
        // Refusal must not change the ordinary unreadable-device and missing-binary branches.
        $path = '/dev/nvme0n1';
        $this->assertSame([[$this->unavailable('smart', $path), [['readable', $path]]]],
            $this->observe('smart', [$path], false));
        $missing = $this->unavailable('smart', $path);
        $missing['error'] = 'smartctl missing';
        $missing['flags'] = ['smartctl_missing'];
        $this->assertSame([[$missing, [['readable', $path], ['lookup', 'smartctl']]]],
            $this->observe('smart', [$path], true, false));
        $this->assertSame([[null, [['lookup', 'nvme']]]], $this->observe('nvme', [$path], true, false));
    }

    /** Pin each backend's existing unavailable shape independently of its parser. */
    private function unavailable(string $backend, string $path): ?array
    {
        return $backend === 'nvme' ? null : [
            'timestamp' => 'fixture', 'kind' => 'smart', 'device' => $path, 'kname' => 'nvme0n1',
            'model' => '', 'serial' => '', 'rota' => 1, 'size' => '', 'error' => 'device unreadable',
            'flags' => ['device_unreadable'], 'severity' => 'warn', 'ok' => false,
        ];
    }

    /** Intercept scripts/lib/storageHealth/deviceProbe.php acquisition boundaries. */
    private function observe(string $backend, array $paths, bool $readable = true, bool $available = true): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('StorageProbeTargetFixture', ['observe', 'operationObserve']).<<<'PHP'
function is_readable($path) { return observe(['readable', $path], $GLOBALS['readable'], 'readable'); }
function pmssCommandPath($name) { return observe(['lookup', $name], $GLOBALS['available'] ? '/fixture/'.$name : '', 'lookup'); }
function pmssStorageHealthProbeCommand($kind, $name, $command) {
    return observe(['probe', $kind, $name, $command], ['command' => 'locked '.$command, 'lock_exit_code' => 75], 'probe');
}
function pmssCommandCapture($command, $timeout) {
    return observe(['capture', $command, $timeout], ['rc' => 0, 'stdout' => $GLOBALS['output'], 'stderr' => ''], 'capture');
}
PHP;
        // Production parsers load normally; only acquisition operations are replaced.
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageHealth/deviceProbe.php',
            'StorageProbeTargetFixture');
        $script .= '$paths = '.var_export($paths, true).';';
        $script .= '$GLOBALS["readable"] = '.var_export($readable, true).';';
        $script .= '$GLOBALS["available"] = '.var_export($available, true).';';
        $script .= '$backend = '.var_export($backend, true).';';
        return $this->pmssRunInlinePhpJson($script.<<<'PHP'
set_error_handler(static function ($level, $message) { throw new \RuntimeException($message); });
$GLOBALS['output'] = $backend === 'smart' ? "SMART Health Status: PASSED\n" : "temperature : 42 C\n";
$probe = __NAMESPACE__.'\\pmssStorageHealthSnapshot'.ucfirst($backend);
$rows = [];
// Reset each trace so a prior successful probe cannot conceal a later acquisition.
foreach ($paths as $path) $rows[] = operationObserve($probe, [['path' => $path, 'kname' => 'nvme0n1'], [], 'fixture']);
echo json_encode($rows);
PHP
        );
    }
}
