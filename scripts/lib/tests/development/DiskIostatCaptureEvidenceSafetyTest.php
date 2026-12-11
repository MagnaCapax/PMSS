<?php
/** Verify scripts/lib/diskIostat.php capture evidence before parsing or publication. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

final class DiskIostatCaptureEvidenceSafetyTest extends TestCase
{
    private const PREFIX = [['discover'], ['sample', ['sda']], ['build', ['sda']], ['capture', 'fixture-iostat', 180]];

    /** Isolate the controller: observe every downstream effect without host probes or writes. */
    private function fixtureScript(): string
    {
        return <<<'PHP'
namespace DiskIostatCaptureEvidenceFixture;
class RuntimeException extends \RuntimeException {}
function pmssDiskIostatDiscoverDevices() { $GLOBALS['events'][] = ['discover']; return ['sda']; }
function pmssDiskIostatSampleDevices($devices) { $GLOBALS['events'][] = ['sample', $devices]; return $devices; }
function pmssDiskIostatBuildCommand($devices) { $GLOBALS['events'][] = ['build', $devices]; return 'fixture-iostat'; }
function pmssCommandCapture($command, $timeout) {
    $GLOBALS['events'][] = ['capture', $command, $timeout];
    return $GLOBALS['response'];
}
function pmssDiskIostatParseLatestSample($raw, $count) {
    $GLOBALS['events'][] = ['parse', $raw, $count];
    return ['diskAwait' => '01'];
}
function pmssDiskIostatWriteSnapshotFiles($path, $sample, $raw) {
    $GLOBALS['events'][] = ['write', $path, $sample, $raw];
    return true;
}
function copy($source, $destination) { $GLOBALS['events'][] = ['copy', $source, $destination]; return true; }
function collect($response, $runner = null) {
    $GLOBALS['response'] = $response;
    $GLOBALS['events'] = [];
    $result = \pmssTestingStdoutCapture(__NAMESPACE__.'\\pmssDiskIostatMain', [$runner]);
    return [$result, $GLOBALS['events']];
}
PHP
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/outputFixture.php'), true).';'
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/diskIostat.php', 'DiskIostatCaptureEvidenceFixture');
    }

    public function testMalformedFieldsStopBeforeParsingWithoutConversionOrStreamConsumption(): void
    {
        $rows = $this->pmssRunInlinePhpJson($this->fixtureScript().<<<'PHP'
set_error_handler(static function ($severity, $message) { throw new \ErrorException($message, 0, $severity); });
echo json_encode(\pmssTestingTextContainerCapture('Device r/s\ngrp1 1\n', static function ($containers, $stream) {
    $valid = ['rc' => 0, 'stdout' => "Device r/s\ngrp1 1\n"];
    $cases = [[], ['rc' => 0], ['stdout' => $valid['stdout']]];
    $values = array_merge([null, false, true, 0.0, 0.5, '0', '', 'success'], array_values($containers));
    foreach (\pmssTestingFieldMutations($valid, ['rc'], $values) as [, $response]) $cases[] = $response;
    foreach (\pmssTestingFieldMutations($valid, ['stdout'],
        array_merge([null, false, true, 0, 1, 0.0], array_values($containers))) as [, $response]) $cases[] = $response;
    $rows = [];
    foreach ($cases as $response) $rows[] = collect($response);
    return [$rows, ftell($stream)];
}));
restore_error_handler();
PHP);
        $this->assertSame([[array_fill(0, 35,
            [[0, "Unable to collect iostat sample (rc=1)\n"], self::PREFIX]), 0], true, false, 0, 0, 0], $rows);
    }

    public function testMalformedContainersCannotSupplyCaptureEvidenceThroughLookupHooks(): void
    {
        $rows = $this->pmssRunInlinePhpJson($this->fixtureScript().<<<'PHP'
set_error_handler(static function ($severity, $message) { throw new \ErrorException($message, 0, $severity); });
echo json_encode(\pmssTestingTextContainerCapture('capture', static function ($containers, $stream) {
    $arrayLike = new class(['rc' => 0, 'stdout' => "Device r/s\ngrp1 1\n"]) extends \ArrayObject {
        public $calls = 0;
        public function offsetExists($key): bool {
            ++$this->calls;
            throw new \Error('unexpected capture lookup');
        }
    };
    $cases = array_merge([null, false, true, 0, 1, -1, 0.0, 'capture'], array_values($containers), [$arrayLike]);
    $rows = [];
    foreach ($cases as $response) $rows[] = collect($response);
    return [$rows, ftell($stream), $arrayLike->calls];
}));
restore_error_handler();
PHP);
        $this->assertSame([[array_fill(0, 18,
            [[0, "Unable to collect iostat sample (rc=1)\n"], self::PREFIX]), 0, 0], true, false, 0, 0, 0], $rows);
    }

    public function testNativeFailuresRetainExitStatusPrecedenceOverMalformedOutput(): void
    {
        $rows = $this->pmssRunInlinePhpJson($this->fixtureScript().<<<'PHP'
$rows = [];
foreach ([1, 124, 127, 137, -1] as $rc) {
    // Missing stdout and an object that throws on conversion cannot mask a real exit status.
    foreach ([['rc' => $rc], ['rc' => $rc, 'stdout' => \pmssTestingStringableValue('', new \Error('conversion'))]] as $response) {
        $rows[] = collect($response);
    }
}
echo json_encode($rows);
PHP);
        $expected = [];
        foreach ([1, 124, 127, 137, -1] as $rc) {
            foreach ([0, 1] as $_) $expected[] = [[0, 'Unable to collect iostat sample (rc='.$rc.")\n"], self::PREFIX];
        }
        $this->assertSame($expected, $rows);
    }

    public function testSuccessfulTextAndInjectedRunnerKeepTheirForwardingAndPublicationOrder(): void
    {
        // Type acceptance forwards exact bytes; the real parser's content policy has separate tests.
        $texts = ["Device r/s\ngrp1 01\n", " \tDevice r/s\r\ngrp1 2.00\r\n", '', '0', "ignored\0bytes"];
        $rows = $this->pmssRunInlinePhpJson($this->fixtureScript().'$texts = '.var_export($texts, true).';'.<<<'PHP'
$rows = [];
foreach ($texts as $raw) $rows[] = collect(['rc' => 0, 'stdout' => $raw, 'stderr' => new \stdClass()]);
$rows[] = collect(null, static function ($command) { $GLOBALS['events'][] = ['runner', $command]; return 123; });
echo json_encode($rows);
PHP);
        $expected = [];
        foreach (array_merge($texts, ['123']) as $index => $raw) {
            $prefix = self::PREFIX;
            if ($index === count($texts)) $prefix[3] = ['runner', 'fixture-iostat'];
            $expected[] = [[0, ''], array_merge($prefix, [['parse', $raw, 1],
                ['write', '/var/run/pmss/iostat', ['diskAwait' => '01'], $raw],
                ['copy', '/var/run/pmss/iostat', '/var/www/iostat']])];
        }
        $this->assertSame($expected, $rows);
    }
}
