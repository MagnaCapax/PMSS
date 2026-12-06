<?php
/** Verify raw UID and cap observations in scripts/lib/network/fireqos.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';

class NetworkFireqosAcquisitionInputSafetyTest extends TestCase
{
    public function testCorruptUidOutputSkipsMarkerReadsAndKeepsLaterAccounts(): void
    {
        $cases = $expected = [];
        foreach (array_merge(iterator_to_array(\pmssTestingNulInsertions(" \t001001\r\n")),
            [null, false, '', 'bad', '-1', '1e3', '1001suffix', (string) PHP_INT_MAX.'0']) as $uid) {
            $cases[] = [$uid, '25', true];
            $expected[] = [['fixtur02' => ['uid' => 1002, 'cap' => null]], $this->events(false)];
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    public function testCorruptCapsKeepTheConfiguredFallbackAndVerifiedRead(): void
    {
        $cases = $expected = [];
        foreach (array_merge(iterator_to_array(\pmssTestingNulInsertions(" \t0025\r\n")),
            [null, false, '', 'bad', '-1', '1e2', '25suffix', '0', (string) PHP_INT_MAX.'0']) as $cap) {
            foreach ([false, true] as $testMode) {
                $cases[] = ['1001', $cap, true, ['throttle' => ['max' => 90]], $testMode];
                $expected[] = [$this->caps(1001, 90), $this->events(true, true, $testMode)];
            }
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    public function testValidObservationsRetainValuesDefaultsAndProbeOrder(): void
    {
        $cases = $expected = [];
        foreach ([['1001', '25', 1001, 25], [" \t001001\r\n", " \t0025\r\n", 1001, 25],
            ['0', '1', 0, 1], [(string) PHP_INT_MAX, (string) PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX],
            ['1001', '0', 1001, 90], ['1001', null, 1001, 90]] as [$rawUid, $rawCap, $uid, $cap]) {
            $cases[] = [$rawUid, $rawCap, true];
            $expected[] = [$this->caps($uid, $cap), $this->events()];
        }
        // An absent marker leaves the account uncapped; an invalid configured cap keeps 100.
        $cases[] = ['1001', '25', false];
        $expected[] = [$this->caps(1001, null), $this->events(true, false)];
        foreach ([[], ['throttle' => ['max' => 0]], ['throttle' => ['max' => 'bad']]] as $config) {
            $cases[] = ['1001', "\0".'25', true, $config];
            $expected[] = [$this->caps(1001, 100), $this->events()];
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    /** Pin the ordered cap map independently of the acquisition implementation. */
    private function caps(int $uid, ?int $cap): array
    {
        return ['fixtur01' => ['uid' => $uid, 'cap' => $cap], 'fixtur02' => ['uid' => 1002, 'cap' => null]];
    }

    /** Keep command bytes, early refusal and root-owner/read-limit requirements explicit. */
    private function events(bool $uidValid = true, bool $markerExists = true, bool $testMode = false): array
    {
        $events = [['path', 'PMSS_TRAFFIC_LIMIT_STATE_DIR', '/var/run/pmss/trafficLimits'],
            ['uid', "id -u 'fixtur01' 2>/dev/null"]];
        if ($uidValid) {
            $events[] = ['marker', '/fixture/state/fixtur01.enabled'];
            if ($markerExists) $events[] = ['read', '/fixture/state/fixtur01.enabled', $testMode ? null : 0, 32];
        }
        return array_merge($events, [['uid', "id -u 'fixtur02' 2>/dev/null"],
            ['marker', '/fixture/state/fixtur02.enabled']]);
    }

    /** Load the real facade beside command and marker shims; no account or filesystem lookup runs. */
    private function observe(array $cases): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('FireqosAcquisitionInputFixture', ['observe', 'operationObserve']);
        $script .= <<<'PHP'
function pmssResolvePathFromEnv($key, $default) {
    return observe(['path', $key, $default], '/fixture/state', 'path');
}
function shell_exec($command) { return observe(['uid', $command], array_shift($GLOBALS['uidOutputs']), 'uid'); }
function is_file($path) {
    return observe(['marker', $path], $path === '/fixture/state/fixtur01.enabled' && $GLOBALS['markerExists'], 'marker');
}
function pmssTestModeEnabled() { return $GLOBALS['testMode']; }
function pmssReadRegularFileContentsVerified($path, $owner, $limit) {
    return observe(['read', $path, $owner, $limit], $GLOBALS['storedCap'], 'read');
}
set_error_handler(static function ($severity, $message) { throw new \ErrorException($message, 0, $severity); });
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/network/fireqos.php', 'FireqosAcquisitionInputFixture');
        $script .= '$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as $case) {
    $GLOBALS['uidOutputs'] = [$case[0], "1002\n"];
    $GLOBALS['storedCap'] = $case[1];
    $GLOBALS['markerExists'] = $case[2];
    $GLOBALS['testMode'] = $case[4] ?? false;
    $rows[] = operationObserve(__NAMESPACE__.'\\networkFireqosUserCaps',
        [$case[3] ?? ['throttle' => ['max' => 90]], ['fixtur01', 'fixtur02']]);
}
restore_error_handler();
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }
}
