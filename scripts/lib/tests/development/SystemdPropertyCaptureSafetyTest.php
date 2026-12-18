<?php
/** Verify systemd property capture shapes without launching commands or converting malformed values. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once __DIR__.'/../../testing/TextContainerTestCase.php';

final class SystemdPropertyCaptureSafetyTest extends LibraryFixtureTestCase
{
    /** Intercept only acquisition; keep the real property parser and integer projection. */
    private function captureScript(): string
    {
        return $this->pmssLibraryFixture('SystemdPropertyCaptureFixture', 'scripts/lib/systemdSliceProperties.php', <<<'PHP'
function exec($command, &$lines, &$exitCode) {
    $GLOBALS['commands'][] = $command;
    [$result, $lines, $exitCode] = $GLOBALS['capture'];
    return $result;
}
PHP
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';');
    }

    public function testMalformedCapturesCannotCertifyPartialPropertiesOrConvertValues(): void
    {
        $rows = $this->pmssRunInlinePhpJson($this->captureScript().<<<'PHP'
$names = ['MemoryCurrent', 'TasksCurrent'];
$empty = ['MemoryCurrent' => '', 'TasksCurrent' => ''];
$valid = ['TasksCurrent=3', ['MemoryCurrent=12', 'TasksCurrent=3'], 0];
$commands = [];
PHP.TextContainerTestCase::pmssTextContainerSource('Ignored=99', <<<'PHP'
    $cases = [];
    foreach (array_merge([null, false, true, 0, 1, 0.0, 1.5], array_values($containers)) as $index => $value) {
        $cases['result '.$index] = [$value, $valid[1], 0];
        // The output container must be an array, even when it could yield plausible text.
        if (!is_array($value)) $cases['container '.$index] = [$valid[0], $value, 0];
        foreach ([0, 1, 2] as $position) {
            $lines = $valid[1];
            array_splice($lines, $position, 0, [$value]);
            $cases['row '.$index.' at '.$position] = [$valid[0], $lines, 0];
        }
    }
    foreach (['0', false, null, 0.0, [], new \stdClass(), $stream, 1, 124, 255] as $index => $status) {
        $cases['status '.$index] = [$valid[0], $valid[1], $status];
    }
    $checks = [];
    foreach ($cases as $name => $capture) {
        $GLOBALS['capture'] = $capture;
        $checks[$name] = [pmssReadSystemdProperties('user-1001.slice', $names) === $empty,
            pmssReadSystemdIntProperties('user-1001.slice', ['MemoryCurrent' => 'memory', 'TasksCurrent' => 'tasks']) === null];
    }
    $expectedCommand = "systemctl show 'user-1001.slice' -p 'MemoryCurrent' -p 'TasksCurrent' 2>/dev/null";
    $checks['commands'] = [$GLOBALS['commands'] === array_fill(0, count($cases) * 2, $expectedCommand), ftell($stream) === 0];
    return $checks;
PHP, ['$names', '$empty', '$valid']));
        $this->assertSame([array_fill_keys(array_keys($rows[0]), [true, true]), true, false, 0, 0, 0], $rows);
    }

    public function testNativeCapturesKeepProjectionDefaultsOrderAndDuplicatePrecedence(): void
    {
        $this->assertSame(array_fill(0, 6, [true, true]), $this->pmssRunInlinePhpJson($this->captureScript().<<<'PHP'
$commands = [];
PHP.FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([
    ['TasksCurrent=3', ['MemoryCurrent=99', 'Ignored=yes', 'MemoryCurrent= 12 ', 'TasksCurrent=3'],
        ['TasksCurrent' => '3', 'MemoryCurrent' => '12'], ['tasks' => 3, 'memory' => 12]],
    ['', [], ['TasksCurrent' => '', 'MemoryCurrent' => ''], null],
    ['MemoryCurrent=0', ['MemoryCurrent=0'], ['TasksCurrent' => '', 'MemoryCurrent' => '0'], ['tasks' => 7, 'memory' => 0]],
    ['0', ['0'], ['TasksCurrent' => '', 'MemoryCurrent' => ''], null],
    ['', ['first' => "\tMemoryCurrent=12\r", 'last' => 'TasksCurrent=3'],
        ['TasksCurrent' => '3', 'MemoryCurrent' => '12'], ['tasks' => 3, 'memory' => 12]],
    ['TasksCurrent=3', ['MemoryCurrent=12', "Ignored=bad\0", 'TasksCurrent=3'],
        ['TasksCurrent' => '', 'MemoryCurrent' => ''], null],
] as [$result, $lines, $expected, $integers]) {
    $capture = [$result, $lines, 0];
    $rows[] = [pmssReadSystemdProperties('user-1001.slice', ['TasksCurrent', 'MemoryCurrent']) === $expected,
        pmssReadSystemdIntProperties('user-1001.slice', ['TasksCurrent' => 'tasks', 'MemoryCurrent' => 'memory'],
            ['TasksCurrent' => 7]) === $integers];
}
PHP)));
    }
}
