<?php
/** Verify complete binary-name validation and guarded watchdog command construction. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/runtime/commandLookup.php';

class RuntimeBinaryNameBoundarySafetyTest extends TestCase
{
    public function testValidNamesKeepTheirExistingGrammar(): void
    {
        foreach (['php', 'python3.11', 'rtorrent', 'helper_test+1', 'A-Z_09.+-', '.', '0'] as $name) {
            $this->assertTrue(\pmssCommandBinaryNameIsSafe($name), $name);
        }
    }

    public function testRawNamesRejectTerminatorsAtEveryPosition(): void
    {
        // A single final LF is the regression case; embedded and repeated bytes stay invalid too.
        foreach (["\n", "\r", "\r\n", "\n\n", "\0", "\t", " ", "\v", "\f"] as $bytes) {
            foreach ([$bytes.'rtorrent', 'rtor'.$bytes.'rent', 'rtorrent'.$bytes] as $name) {
                $this->assertFalse(\pmssCommandBinaryNameIsSafe($name), bin2hex($name));
            }
        }
        foreach (['', '../php', '/bin/php', 'php;id', 'php|id', 'php&&id'] as $name) {
            $this->assertFalse(\pmssCommandBinaryNameIsSafe($name), $name);
        }
    }

    public function testWatchdogSkipsMalformedNamesBeforeBuildingSignalCommands(): void
    {
        $expected = [];
        foreach ([9, 15, 9] as $signal) {
            $expected[] = [
                "killall '-{$signal}' '-u' 'fixtur01' '--' 'rtorrent' 2>/dev/null",
                "killall '-{$signal}' '-u' 'fixtur01' '--' 'helper_test+1' 2>/dev/null",
            ];
        }
        // Both normal signals and the legacy fallback retain command bytes and ordering.
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach ([9, 15, 0] as $signal) {
    $GLOBALS['commands'] = [];
    pmssUserWatchdogTerminateProcesses('fixtur01', [
        "rtorrent\n", 'rtorrent', "\nrtorrent", "rtor\nrent", "rtorrent\r\n",
        "rtorrent\0", "rtorrent\t", 'two words', '-rtorrent', 'php;id', '',
        null, false, 1, [], new \stdClass(), 'helper_test+1',
    ], $signal);
    $rows[] = $GLOBALS['commands'];
}
echo json_encode($rows);
PHP));
    }

    public function testLookupRetainsSurroundingWhitespaceNormalization(): void
    {
        $this->assertSame(array_fill(0, 4, ['/fixture/bin/php',
            ["command -v 'php' 2>/dev/null"], ['/fixture/bin/php']]),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (['php', ' php ', "php\n", "\tphp\r\n"] as $name) {
    $GLOBALS['commands'] = $GLOBALS['probes'] = [];
    $path = pmssCommandPath($name);
    $rows[] = [$path, $GLOBALS['commands'], $GLOBALS['probes']];
}
echo json_encode($rows);
PHP));
    }

    public function testInvalidLookupNamesStillStopBeforeShellAndExecutableProbes(): void
    {
        $this->assertSame(array_fill(0, 6, ['', [], []]),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (['', '../php', 'php;id', "ph\np", "php\0", "\0php\n"] as $name) {
    $GLOBALS['commands'] = $GLOBALS['probes'] = [];
    $path = pmssCommandPath($name);
    $rows[] = [$path, $GLOBALS['commands'], $GLOBALS['probes']];
}
echo json_encode($rows);
PHP));
    }

    /** Intercept every command; no lookup, account probe or signal runs on the host. */
    private function fixture(): string
    {
        return 'namespace RuntimeBinaryNameBoundaryFixture; require_once '
            .var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';'.<<<'PHP'
function pmssValidateUsername($username) { return $username === 'fixtur01'; }
function passthru($command) { $GLOBALS['commands'][] = $command; }
function shell_exec($command) {
    $GLOBALS['commands'][] = $command;
    return "/fixture/bin/php\n";
}
function is_executable($path) { $GLOBALS['probes'][] = $path; return true; }
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/commandLookup.php', 'RuntimeBinaryNameBoundaryFixture')
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/watchdogProcess.php', 'RuntimeBinaryNameBoundaryFixture');
    }
}
