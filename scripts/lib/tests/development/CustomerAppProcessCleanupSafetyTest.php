<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/scriptsIncAppProcess.php';

/** Fault coverage for streams owned by etc/skel/www/scriptsIncAppProcess.php. */
class CustomerAppProcessCleanupSafetyTest extends TestCase
{
    public function testNativeHeaderInspectionClosesBeforeScanningOrRethrowing(): void
    {
        $cases = ['native', 'script', 'env', 'empty', 'short', 'missing', 'open-false', 'read-false',
            'read-throw', 'close-throw', 'read-close-throw'];
        // Export only the reader; memory streams and synthetic proc results avoid host observations.
        $script = \PMSS\Testing\ProcessFixture\source('CustomerAppHeaderFixture', ['caseKinds']).<<<'PHP'
use function pmssTestingMemoryStreamCreate, pmssTestingMemoryStreamClose, pmssTestingStreamOperationCapture;
function readlink($path) { return 'fixture-mount'; }
function realpath($path) {
    $GLOBALS['events'][] = ['resolve', $path];
    return $GLOBALS['case'] === 'missing' ? false : $path;
}
function fopen($path, $mode) {
    $GLOBALS['events'][] = ['open', $path, $mode];
    return $GLOBALS['case'] === 'open-false' ? false : ($GLOBALS['handles'][0] = pmssTestingMemoryStreamCreate());
}
function fgets($handle, $length) {
    $GLOBALS['events'][] = ['read', $length];
    if (in_array($GLOBALS['case'], ['read-throw', 'read-close-throw'], true)) throw $GLOBALS['faults']['read'];
    return ['native' => "ELF\0", 'script' => "#!/usr/bin/python3\n", 'env' => "#!/usr/bin/env python3\n",
        'empty' => '', 'short' => '#!', 'read-false' => false][$GLOBALS['case']] ?? '';
}
function fclose($handle) {
    return pmssTestingMemoryStreamClose($handle, $GLOBALS['events'],
        in_array($GLOBALS['case'], ['close-throw', 'read-close-throw'], true) ? $GLOBALS['faults']['close'] : null);
}
function glob($pattern, $flags) { $GLOBALS['events'][] = ['scan', $pattern, $flags]; return []; }
PHP;
        $script .= \pmssTestingFunctionExport('pmssCustomerNativePidsRead', 'CustomerAppHeaderFixture');
        $script .= '$cases = '.var_export($cases, true).';'.<<<'PHP'
$results = [];
foreach ($cases as $case) {
    foreach (caseKinds(['read' => 'read fault', 'close' => 'close fault'], strpos($case, 'throw') !== false) as $kind) {
        $GLOBALS['case'] = $case;
        [$result, $caught, $live] = pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssCustomerNativePidsRead', $GLOBALS['handles'], [['/fixture/app'], '/fixture/proc', 1001]);
        $expectedFailure = in_array($case, ['close-throw', 'read-close-throw'], true)
            ? $GLOBALS['faults']['close'] : $GLOBALS['faults']['read'];
        $results[] = [$case, $result, $caught === $expectedFailure, (bool) $live, $GLOBALS['events']];
    }
}
echo json_encode($results);
PHP;
        $rows = [];
        foreach ($cases as $case) {
            $expected = [['resolve', '/fixture/app']];
            if ($case !== 'missing') $expected[] = ['open', '/fixture/app', 'rb'];
            if (!in_array($case, ['missing', 'open-false'], true)) {
                $expected[] = ['read', 160];
                $expected[] = ['close'];
            }
            if (in_array($case, ['script', 'env'], true)) $expected[] = ['resolve', '/usr/bin/python3'];
            $throws = strpos($case, 'throw') !== false;
            if (!$throws) $expected[] = ['scan', '/fixture/proc/*', GLOB_ONLYDIR];
            array_push($rows, ...array_fill(0, $throws ? 2 : 1, [$case, $throws ? null : [], true, false, $expected]));
        }
        $this->assertSame($rows, $this->pmssRunInlinePhpJson($script));
    }

    public function testToggleLockClosesAfterAcquisitionLaunchAndUnlockFaults(): void
    {
        $cases = ['system', 'selected', 'selected-false', 'no-directory', 'open-false', 'busy', 'unlock-false',
            'open-throw', 'lock-throw', 'launch-throw', 'selected-throw', 'unlock-throw', 'close-throw',
            'launch-unlock-throw', 'unlock-close-throw', 'launch-close-throw'];
        // Deluge uses the same lock lifetime without loading qBittorrent configuration helpers.
        $script = \PMSS\Testing\ProcessFixture\source('CustomerAppLockFixture', ['caseKinds']).<<<'PHP'
use function pmssTestingMemoryStreamCreate, pmssTestingMemoryStreamClose, pmssTestingStreamOperationCapture;
function is_dir($path) { return $GLOBALS['case'] !== 'no-directory'; }
function is_link($path) {
    return strpos($GLOBALS['case'], 'selected') === 0 && substr($path, -8) === '/default';
}
function fopen($path, $mode) {
    $GLOBALS['events'][] = ['open', $path, $mode];
    if ($GLOBALS['case'] === 'open-throw') throw $GLOBALS['faults']['operation'];
    return $GLOBALS['case'] === 'open-false' ? false : ($GLOBALS['handles'][0] = pmssTestingMemoryStreamCreate());
}
function flock($handle, $operation) {
    $GLOBALS['events'][] = [$operation === LOCK_UN ? 'unlock' : 'lock', $operation];
    if ($operation === LOCK_UN) {
        if (strpos($GLOBALS['case'], 'unlock-throw') !== false || $GLOBALS['case'] === 'unlock-close-throw')
            throw $GLOBALS['faults']['unlock'];
        return $GLOBALS['case'] !== 'unlock-false';
    }
    if ($GLOBALS['case'] === 'lock-throw') throw $GLOBALS['faults']['operation'];
    return $GLOBALS['case'] !== 'busy';
}
function fclose($handle) {
    return pmssTestingMemoryStreamClose($handle, $GLOBALS['events'],
        strpos($GLOBALS['case'], 'close-throw') !== false ? $GLOBALS['faults']['close'] : null);
}
PHP;
        $script .= \pmssTestingFunctionExport('pmssCustomerTorrentClientToggleStart', 'CustomerAppLockFixture');
        $script .= '$cases = '.var_export($cases, true).';'.<<<'PHP'
$results = [];
foreach ($cases as $case) {
    foreach (caseKinds(['operation' => 'operation fault', 'unlock' => 'unlock fault', 'close' => 'close fault'], strpos($case, 'throw') !== false) as $kind) {
        $GLOBALS['case'] = $case;
        $system = static function (): void {
            $GLOBALS['events'][] = ['system'];
            if (strpos($GLOBALS['case'], 'launch-') === 0) throw $GLOBALS['faults']['operation'];
        };
        $selected = static function ($command): bool {
            $GLOBALS['events'][] = ['selected', $command];
            if ($GLOBALS['case'] === 'selected-throw') throw $GLOBALS['faults']['operation'];
            return $GLOBALS['case'] !== 'selected-false';
        };
        [$result, $caught, $live] = pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssCustomerTorrentClientToggleStart', $GLOBALS['handles'], ['deluge', $system, '/fixture', $selected]);
        $expectedFailure = strpos($case, 'close-throw') !== false ? $GLOBALS['faults']['close']
            : (strpos($case, 'unlock-throw') !== false ? $GLOBALS['faults']['unlock'] : $GLOBALS['faults']['operation']);
        $results[] = [$case, $result, $caught === $expectedFailure, (bool) $live, $GLOBALS['events']];
    }
}
echo json_encode($results);
PHP;
        $rows = [];
        foreach ($cases as $case) {
            $expected = [];
            if ($case !== 'no-directory') $expected[] = ['open', '/fixture/.config/pmss/torrentClients/deluge.lock', 'ce'];
            if (!in_array($case, ['no-directory', 'open-false', 'open-throw'], true)) $expected[] = ['lock', LOCK_EX | LOCK_NB];
            if (!in_array($case, ['open-false', 'open-throw', 'busy', 'lock-throw'], true)) {
                $expected[] = strpos($case, 'selected') === 0
                    ? ['selected', 'cd ~; php ~/www/torrentClientsResolve.php deluge --launch both >/dev/null 2>&1']
                    : ['system'];
            }
            if (!in_array($case, ['no-directory', 'open-false', 'open-throw'], true)) {
                if ($case !== 'busy') $expected[] = ['unlock', LOCK_UN];
                $expected[] = ['close'];
            }
            $expectedResult = strpos($case, 'throw') !== false ? null
                : !in_array($case, ['open-false', 'busy', 'selected-false'], true);
            array_push($rows, ...array_fill(0, strpos($case, 'throw') !== false ? 2 : 1,
                [$case, $expectedResult, true, false, $expected]));
        }
        $this->assertSame($rows, $this->pmssRunInlinePhpJson($script));
    }
}
