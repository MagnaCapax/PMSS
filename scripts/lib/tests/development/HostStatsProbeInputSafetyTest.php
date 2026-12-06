<?php
/** Verify host-stat latency selectors and journal link observations without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/systemStats.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

class HostStatsProbeInputSafetyTest extends TestCase
{
    /** A directory shim claiming success cannot rescue a malformed selector. */
    public function testMalformedLatencySelectorsNeverReachDirectoryOrLatencyProbes(): void
    {
        $cases = [];
        foreach (['', "\0", "\0/fixture", "/fix\0ture", "/fixture\0", "/fixture\0/valid"] as $path) {
            $cases[] = ['kind' => 'latency', 'path' => $path];
        }
        $this->assertSame(array_fill(0, count($cases), ['na', [['mode']]]), $this->observe($cases));
    }

    /** Test mode must short-circuit both valid and malformed production targets. */
    public function testTestModeStillPrecedesAllDirectoryAndLatencyProbes(): void
    {
        $cases = [];
        foreach (['/', '/home', 'relative', '', "\0/fixture", "/fixture\0"] as $path) {
            $cases[] = ['kind' => 'latency', 'path' => $path, 'mode' => true];
        }
        $this->assertSame(array_fill(0, count($cases), ['na', [['mode']]]), $this->observe($cases));
    }

    /** Preserve nullable readings, rounding, saturation readings and non-directory skips. */
    public function testValidLatencySelectorsRetainBytesKeepFlagAndFormatting(): void
    {
        $cases = $expected = [];
        foreach (['/', '/home', 'relative', '0', './-name', " /fixture/space 'quote\t"] as $path) {
            foreach ([[null, 'na'], [0, '0.0ms'], [0.04, '0.0ms'], [1.25, '1.3ms'], [60000, '60000.0ms']] as [$value, $text]) {
                $cases[] = ['kind' => 'latency', 'path' => $path, 'value' => $value];
                $expected[] = [$text, [['mode'], ['directory', $path], ['latency', $path, true]]];
            }
            $cases[] = ['kind' => 'latency', 'path' => $path, 'directory' => false];
            $expected[] = ['na', [['mode'], ['directory', $path]]];
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    /** A plausible device suffix must not authorize further reads after link corruption. */
    public function testCorruptOrMissingJournalLinksCannotSelectAValidFinalComponent(): void
    {
        $cases = [];
        // Prefix corruption disappears under basename(); validate the entire observation first.
        foreach ([false, '', "\0", "\0/md1", "../../de\0vices/md1", "../../devices/md1\0",
            "../../devices/md1\0/", "../../devices/\0/md1"] as $link) {
            $cases[] = ['kind' => 'journal', 'link' => $link];
        }
        $this->assertSame(array_fill(0, count($cases), ['na', [['read', '/fixture/mounts'],
            ['link', '/fixture/sys/9:1']]]), $this->observe($cases));
    }

    /** Relative, absolute and trailing-slash links keep their original device matching. */
    public function testValidJournalLinksRetainDeviceSelectionAndReadOrder(): void
    {
        $cases = $expected = [];
        foreach ([['../../devices/md1', 'md1'], ['/sys/devices/md1', 'md1'], ['md1', 'md1'],
            ['../../devices/dm-0', 'dm-0'], ['/sys/devices/nvme0n1p1', 'nvme0n1p1'], ['../../devices/md1/', 'md1']] as [$link, $device]) {
            $cases[] = ['kind' => 'journal', 'link' => $link, 'entries' => ['.', '..', $device.'-8']];
            $expected[] = ['0/0/na/na/na/na/na/na/na', [['read', '/fixture/mounts'],
                ['link', '/fixture/sys/9:1'], ['scan', '/fixture/journal'], ['read', '/fixture/journal/'.$device.'-8/info']]];
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    /** Failed, missing and ambiguous discovery still cannot supply a journal measurement. */
    public function testJournalDiscoveryFailuresStillSkipTheInfoRead(): void
    {
        $cases = [];
        foreach ([false, [], ['.', '..'], ['md2-8'], ['md1-8', 'md1-9']] as $entries) {
            $cases[] = ['kind' => 'journal', 'link' => '../../devices/md1', 'entries' => $entries];
        }
        $this->assertSame(array_fill(0, count($cases), ['na', [['read', '/fixture/mounts'],
            ['link', '/fixture/sys/9:1'], ['scan', '/fixture/journal']]]), $this->observe($cases));
    }

    /** Intercept scripts/lib/systemStats/observe.php acquisition; retain real path guards and parsers. */
    private function observe(array $cases): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('HostStatsProbeInputFixture', ['observe', 'operationObserve']);
        $script .= 'require '.var_export(dirname(__DIR__, 2).'/systemStats.php', true).';'.<<<'PHP'
function pmssTestModeEnabled() { return observe(['mode'], $GLOBALS['case']['mode'] ?? false); }
function is_dir($path) { return observe(['directory', $path], $GLOBALS['case']['directory'] ?? true); }
function pmssIopingMedianMs($path, $keep) { return observe(['latency', $path, $keep], $GLOBALS['case']['value'] ?? null); }
function pmssReadRegularFileContents($path) {
    return observe(['read', $path], $path === '/fixture/mounts'
        ? "48 29 9:1 / /home rw - ext4 /dev/md1 rw\n" : "0 transactions (0 requested), each up to 1 blocks\n");
}
function readlink($path) { return observe(['link', $path], $GLOBALS['case']['link']); }
function scandir($path) { return observe(['scan', $path], $GLOBALS['case']['entries'] ?? ['md1-8']); }
PHP;
        $script .= \pmssTestingFunctionExports(['pmssSystemStatsIopingMs', 'pmssSystemStatsJbd2HomeRead'], 'HostStatsProbeInputFixture');
        $script .= '$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as $case) {
    $GLOBALS['case'] = $case;
    $rows[] = $case['kind'] === 'latency' ? operationObserve(__NAMESPACE__.'\\pmssSystemStatsIopingMs', [$case['path']])
        : operationObserve(__NAMESPACE__.'\\pmssSystemStatsJbd2HomeRead', ['/fixture/mounts', '/fixture/sys', '/fixture/journal']);
}
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }
}
