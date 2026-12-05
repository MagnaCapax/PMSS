<?php
/** Verify inode-density capture validation without commands or filesystem observations. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class HomeInodeDensityCaptureSafetyTest extends TestCase
{
    public function testNonTextCapturesKeepParseWarningWithoutConversion(): void
    {
        $script = $this->fixture().<<<'PHP'
$containers = \pmssTestingTextContainerValues('4096 1024 128', $stream, 'conversion fault');
$values = array_merge([null, false, true, 0, 1, -1, 1.5, INF, NAN], array_values($containers));
$rows = [];
try {
    foreach ($values as $value) $rows[] = check(['stdout' => $value]);
    $rows[] = check([]);
    $stillOpen = is_resource($stream);
} finally {
    \fclose($stream);
}
echo json_encode([$rows, $stillOpen, is_resource($containers['closed']),
    $containers['stringable']->calls, $containers['exception']->calls, $containers['error']->calls]);
PHP;
        $this->assertSame([array_fill(0, 19, $this->parseFailure()), true, false, 0, 0, 0],
            $this->pmssRunInlinePhpJson($script));
    }

    public function testNulAnywhereInCaptureCannotCertifyDensity(): void
    {
        $raw = "4096 1024 128\nignored output";
        $script = $this->fixture().'$raw = '.var_export($raw, true).';'.<<<'PHP'
$rows = [];
foreach (\pmssTestingNulInsertions($raw) as $value) {
    $rows[] = [pmssFilesystemStatLineParse($value), check(['stdout' => $value])];
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, strlen($raw) + 1, [null, $this->parseFailure()]),
            $this->pmssRunInlinePhpJson($script));
    }

    public function testValidCapturesRetainNormalizationFirstLineAndPayload(): void
    {
        $cases = ['4096 1024 128', " \t4096 1024 128\r\n", "\n4096 1024 128\nignored output",
            "4096 1024 128 extra\n1 1 1", "004096\t001024  000128\r\n"];
        $script = $this->fixture().'$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as $value) $rows[] = check(['stdout' => $value]);
echo json_encode($rows);
PHP;
        $expected = array_merge($this->probeEvents(), [
            ['json', ['event' => 'home_inode_density', 'status' => 'ok', 'path' => '/fixture/home',
                'block_size' => 4096, 'blocks' => 1024, 'inodes' => 128,
                'bytes_per_inode' => 32768, 'threshold_bytes' => 262144]],
            ['log', '[OK] Home inode density is 32.0 KiB per inode on /fixture/home (threshold 256.0 KiB per inode)'],
        ]);
        $this->assertSame(array_fill(0, count($cases), $expected), $this->pmssRunInlinePhpJson($script));
    }

    public function testCommandFailuresRetainPrecedenceOverCaptureParsing(): void
    {
        $statuses = [1, 124, 137, false, true, null, '0'];
        $script = $this->fixture().'$statuses = '.var_export($statuses, true).';'.<<<'PHP'
$rows = [];
foreach ($statuses as $rc) $rows[] = check(['stdout' => "4096 1024 128\0"], $rc);
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($statuses as $rc) {
            $expected[] = array_merge($this->probeEvents(), [
                ['log', '[WARN] Unable to inspect home inode density for /fixture/home (stat rc='.$rc.')'],
                ['json', ['event' => 'home_inode_density', 'status' => 'warn', 'path' => '/fixture/home',
                    'reason' => 'stat_failed', 'rc' => $rc]],
            ]);
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Pin the existing warning and structured fallback independently of the parser. */
    private function parseFailure(): array
    {
        return array_merge($this->probeEvents(), [
            ['log', '[WARN] Unable to parse home inode density from stat output for /fixture/home'],
            ['json', ['event' => 'home_inode_density', 'status' => 'warn', 'path' => '/fixture/home', 'reason' => 'parse_failed']],
        ]);
    }

    private function probeEvents(): array
    {
        return [['directory', '/fixture/home'], ['build', 'stat', ['-f', '-c', '%S %b %c', '/fixture/home']],
            ['step', 'Inspecting home filesystem inode density', 'fixture-stat']];
    }

    /** Load scripts/lib/update/filesystem.php and its stat module with every host operation intercepted. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('HomeInodeCaptureFixture', ['observe']).'require_once '
            .var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function is_dir($path) { return observe(['directory', $path], true, 'directory'); }
function pmssBuildCommand($binary, $args) { return observe(['build', $binary, $args], 'fixture-stat', 'build'); }
function runStep($description, $command) {
    observe(['step', $description, $command], null, 'step');
    $GLOBALS['PMSS_LAST_COMMAND_OUTPUT'] = $GLOBALS['capture'];
    return $GLOBALS['rc'];
}
function pmssLogJson($payload) { observe(['json', $payload], null, 'json'); }
function check($capture, $rc = 0) {
    $GLOBALS['capture'] = $capture;
    $GLOBALS['rc'] = $rc;
    $GLOBALS['events'] = [];
    pmssHomeInodeDensityCheck(static function ($message) { observe(['log', $message], null, 'log'); }, '/fixture/home', 262144);
    return $GLOBALS['events'];
}
\set_error_handler(static function ($level, $message) { throw new \ErrorException($message, 0, $level); });
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/update/filesystem.php',
            'HomeInodeCaptureFixture', ['filesystemStat.php']);
    }
}
