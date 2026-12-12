<?php
/** Verify identity probe evidence in scripts/lib/runtime/commandDiagnostics.php without host observations. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RuntimeForkDiagnosticsIdentitySafetyTest extends TestCase
{
    public function testMalformedIdentitiesKeepValidSiblingsWithoutConversion(): void
    {
        $result = $this->observe(<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('17', static function ($containers, $stream) {
    $cases = ['null' => [null, null], 'false' => [false, null], 'true' => [true, null],
        'negative' => [-1, null], 'float' => [17.0, null], 'fraction' => [1.5, null],
        'inf' => [INF, null], 'negative-inf' => [-INF, null], 'nan' => [NAN, null],
        'empty' => ['', null], 'digits' => ['17', null], 'nul' => ["17\0", null],
        'zero' => [0, '0'], 'positive' => [17, '17'], 'maximum' => [PHP_INT_MAX, (string) PHP_INT_MAX]];
    foreach ($containers as $case => $value) $cases['container-'.$case] = [$value, null];
    $rows = [];
    foreach (['getmypid', 'posix_geteuid', 'posix_getuid'] as $probe) foreach ($cases as $case => [$value, $expected]) {
        $values = ['getmypid' => 17, 'posix_geteuid' => 0, 'posix_getuid' => 23];
        $values[$probe] = $value;
        // Expected fragments are specified separately from the intercepted probe values.
        $ids = ['getmypid' => '17', 'posix_geteuid' => '0', 'posix_getuid' => '23'];
        $ids[$probe] = $probe === 'getmypid' && $case === 'zero' ? null : $expected;
        $rows[] = [$probe, $case, collect($values), $ids];
    }
    return [$rows, ftell($stream)];
}));
PHP
        );
        $this->assertSame([true, false, 0, 0, 0], array_slice($result, 1));
        [$rows, $position] = $result[0];
        $this->assertSame(0, $position);
        foreach ($rows as [$probe, $case, $actual, $ids]) {
            $this->assertSame($this->expected($ids), $actual, $probe.' '.$case);
        }
    }

    public function testMissingProbesKeepOmittedFieldsAndProbeOrder(): void
    {
        $rows = $this->observe(<<<'PHP'
$rows = [];
for ($mask = 0; $mask < 8; ++$mask) {
    $available = [];
    foreach (['getmypid', 'posix_geteuid', 'posix_getuid'] as $index => $probe) $available[$probe] = (bool) ($mask & (1 << $index));
    $rows[] = collect(['getmypid' => 17, 'posix_geteuid' => 0, 'posix_getuid' => 23], $available);
}
echo json_encode($rows);
PHP
        );
        foreach ($rows as $mask => $actual) {
            $this->assertSame($this->expected(['getmypid' => $mask & 1 ? '17' : null,
                'posix_geteuid' => $mask & 2 ? '0' : null, 'posix_getuid' => $mask & 4 ? '23' : null], $mask), $actual);
        }
    }

    public function testProbeFaultsRetainIdentityBeforeLoggingOrHostReads(): void
    {
        $rows = $this->observe(<<<'PHP'
$rows = [];
foreach ([\RuntimeException::class, \Error::class] as $kind) foreach (['getmypid', 'posix_geteuid', 'posix_getuid'] as $probe) {
    $failure = new $kind('identity probe fault');
    $GLOBALS['faults'] = [$probe => $failure];
    [, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\collect', [['getmypid' => 17, 'posix_geteuid' => 0, 'posix_getuid' => 23]]);
    $rows[] = [$caught === $failure, $GLOBALS['logs'], $GLOBALS['events']];
}
echo json_encode($rows);
PHP
        );
        $events = [];
        foreach ($rows as $index => [$same, $logs, $actualEvents]) {
            if ($index % 3 === 0) $events = [];
            $probe = ['getmypid', 'posix_geteuid', 'posix_getuid'][$index % 3];
            $events = array_merge($events, ['exists:'.$probe, $probe]);
            $this->assertSame([true, [], $events], [$same, $logs, $actualEvents]);
        }
    }

    /** Intercept all identity and host probes; only memory streams enter the fixture. */
    private function observe(string $script): array
    {
        return $this->pmssRunInlinePhpJson(\PMSS\Testing\ProcessFixture\source('ForkIdentityFixture', ['observe'])
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function function_exists($name) { return observe('exists:'.$name, $GLOBALS['available'][$name]); }
function getmypid() { return observe('getmypid', $GLOBALS['values']['getmypid'], 'getmypid'); }
function posix_geteuid() { return observe('posix_geteuid', $GLOBALS['values']['posix_geteuid'], 'posix_geteuid'); }
function posix_getuid() { return observe('posix_getuid', $GLOBALS['values']['posix_getuid'], 'posix_getuid'); }
function opendir($path) { return observe('open', false); }
function is_readable($path) { return false; }
function pmssCgroupSelfPath() { return observe('cgroup', ''); }
function collect(array $values, array $available = []): array {
    unset($GLOBALS['PMSS_LAST_FORK_DIAG_AT'], $GLOBALS['PMSS_LAST_FORK_DIAG_CONTEXT']);
    $GLOBALS['values'] = $values;
    $GLOBALS['available'] = $available + array_fill_keys(array_keys($values), true);
    $GLOBALS['logs'] = $GLOBALS['events'] = [];
    pmssDumpForkDiagnostics(' identity-fixture ', static function ($line) { $GLOBALS['logs'][] = $line; });
    return [$GLOBALS['logs'], $GLOBALS['events']];
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/commandDiagnostics.php', 'ForkIdentityFixture')
            .$script);
    }

    private function expected(array $ids, int $mask = 7): array
    {
        $line = '[FORK] diag: context=identity-fixture';
        if ($ids['getmypid'] !== null) $line .= ' pid='.$ids['getmypid'];
        if ($ids['posix_getuid'] !== null || $ids['posix_geteuid'] !== null) {
            $line .= ' uid='.($ids['posix_getuid'] ?? 'n/a').' euid='.($ids['posix_geteuid'] ?? 'n/a');
        }
        $events = [];
        foreach (array_keys($ids) as $index => $probe) {
            $events[] = 'exists:'.$probe;
            if ($mask & (1 << $index)) $events[] = $probe;
        }
        return [[$line, '[FORK] diag: kernel procs=n/a pid_max=n/a threads_max=n/a loadavg=n/a'],
            array_merge($events, ['open', 'cgroup'])];
    }
}
