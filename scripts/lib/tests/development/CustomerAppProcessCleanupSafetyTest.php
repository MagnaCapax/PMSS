<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/scriptsIncAppProcess.php';

/** Fault coverage for streams owned by etc/skel/www/scriptsIncAppProcess.php. */
class CustomerAppProcessCleanupSafetyTest extends TestCase
{
    public function testNativeHeaderInspectionClosesBeforeScanningOrRethrowing(): void
    {
        // Export only the reader; memory streams and synthetic proc results avoid host observations.
        $script = 'namespace CustomerAppHeaderFixture; require '.var_export(dirname(__DIR__, 2).'/testing/filesystem.php', true).';'.<<<'PHP'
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
    if (in_array($GLOBALS['case'], ['read-throw', 'read-close-throw'], true)) throw $GLOBALS['failure'];
    return ['native' => "ELF\0", 'script' => "#!/usr/bin/python3\n", 'env' => "#!/usr/bin/env python3\n",
        'empty' => '', 'short' => '#!', 'read-false' => false][$GLOBALS['case']] ?? '';
}
function fclose($handle) {
    return pmssTestingMemoryStreamClose($handle, $GLOBALS['events'],
        in_array($GLOBALS['case'], ['close-throw', 'read-close-throw'], true) ? $GLOBALS['closeFailure'] : null);
}
function glob($pattern, $flags) { $GLOBALS['events'][] = ['scan', $pattern, $flags]; return []; }
PHP;
        $script .= \pmssTestingFunctionExport('pmssCustomerNativePidsRead', 'CustomerAppHeaderFixture');
        $script .= <<<'PHP'
$results = [];
foreach (['native', 'script', 'env', 'empty', 'short', 'missing', 'open-false', 'read-false',
    'read-throw', 'close-throw', 'read-close-throw'] as $case) {
    foreach (strpos($case, 'throw') === false ? [null] : ['RuntimeException', 'Error'] as $kind) {
        $GLOBALS['case'] = $case; $GLOBALS['events'] = []; $GLOBALS['handles'] = [];
        $GLOBALS['failure'] = $kind === null ? null : new $kind('read fault');
        $GLOBALS['closeFailure'] = $kind === null ? null : new $kind('close fault');
        [$result, $caught, $live] = pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssCustomerNativePidsRead', $GLOBALS['handles'], [['/fixture/app'], '/fixture/proc', 1001]);
        $expectedFailure = in_array($case, ['close-throw', 'read-close-throw'], true)
            ? $GLOBALS['closeFailure'] : $GLOBALS['failure'];
        $results[] = [$case, $result, $caught === $expectedFailure, (bool) $live, $GLOBALS['events']];
    }
}
echo json_encode($results);
PHP;
        $results = $this->pmssRunInlinePhpJson($script);
        $this->assertSame(14, count($results));
        foreach ($results as [$case, $result, $sameFailure, $live, $events]) {
            $expected = [['resolve', '/fixture/app']];
            if ($case !== 'missing') $expected[] = ['open', '/fixture/app', 'rb'];
            if (!in_array($case, ['missing', 'open-false'], true)) {
                $expected[] = ['read', 160];
                $expected[] = ['close'];
            }
            if (in_array($case, ['script', 'env'], true)) $expected[] = ['resolve', '/usr/bin/python3'];
            $throws = strpos($case, 'throw') !== false;
            if (!$throws) $expected[] = ['scan', '/fixture/proc/*', GLOB_ONLYDIR];
            $this->assertSame([$throws ? null : [], true, false, $expected],
                [$result, $sameFailure, $live, $events], $case);
        }
    }

    public function testToggleLockClosesAfterAcquisitionLaunchAndUnlockFaults(): void
    {
        // Deluge uses the same lock lifetime without loading qBittorrent configuration helpers.
        $script = 'namespace CustomerAppLockFixture; require '.var_export(dirname(__DIR__, 2).'/testing/filesystem.php', true).';'.<<<'PHP'
use function pmssTestingMemoryStreamCreate, pmssTestingMemoryStreamClose, pmssTestingStreamOperationCapture;
function is_dir($path) { return $GLOBALS['case'] !== 'no-directory'; }
function is_link($path) {
    return strpos($GLOBALS['case'], 'selected') === 0 && substr($path, -8) === '/default';
}
function fopen($path, $mode) {
    $GLOBALS['events'][] = ['open', $path, $mode];
    if ($GLOBALS['case'] === 'open-throw') throw $GLOBALS['failure'];
    return $GLOBALS['case'] === 'open-false' ? false : ($GLOBALS['handles'][0] = pmssTestingMemoryStreamCreate());
}
function flock($handle, $operation) {
    $GLOBALS['events'][] = [$operation === LOCK_UN ? 'unlock' : 'lock', $operation];
    if ($operation === LOCK_UN) {
        if (strpos($GLOBALS['case'], 'unlock-throw') !== false || $GLOBALS['case'] === 'unlock-close-throw')
            throw $GLOBALS['unlockFailure'];
        return $GLOBALS['case'] !== 'unlock-false';
    }
    if ($GLOBALS['case'] === 'lock-throw') throw $GLOBALS['failure'];
    return $GLOBALS['case'] !== 'busy';
}
function fclose($handle) {
    return pmssTestingMemoryStreamClose($handle, $GLOBALS['events'],
        strpos($GLOBALS['case'], 'close-throw') !== false ? $GLOBALS['closeFailure'] : null);
}
PHP;
        $script .= \pmssTestingFunctionExport('pmssCustomerTorrentClientToggleStart', 'CustomerAppLockFixture');
        $script .= <<<'PHP'
$results = [];
foreach (['system', 'selected', 'selected-false', 'no-directory', 'open-false', 'busy', 'unlock-false',
    'open-throw', 'lock-throw', 'launch-throw', 'selected-throw', 'unlock-throw', 'close-throw',
    'launch-unlock-throw', 'unlock-close-throw', 'launch-close-throw'] as $case) {
    foreach (strpos($case, 'throw') === false ? [null] : ['RuntimeException', 'Error'] as $kind) {
        $GLOBALS['case'] = $case; $GLOBALS['events'] = []; $GLOBALS['handles'] = [];
        $GLOBALS['failure'] = $kind === null ? null : new $kind('operation fault');
        $GLOBALS['unlockFailure'] = $kind === null ? null : new $kind('unlock fault');
        $GLOBALS['closeFailure'] = $kind === null ? null : new $kind('close fault');
        $system = static function (): void {
            $GLOBALS['events'][] = ['system'];
            if (strpos($GLOBALS['case'], 'launch-') === 0) throw $GLOBALS['failure'];
        };
        $selected = static function ($command): bool {
            $GLOBALS['events'][] = ['selected', $command];
            if ($GLOBALS['case'] === 'selected-throw') throw $GLOBALS['failure'];
            return $GLOBALS['case'] !== 'selected-false';
        };
        [$result, $caught, $live] = pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssCustomerTorrentClientToggleStart', $GLOBALS['handles'], ['deluge', $system, '/fixture', $selected]);
        $expectedFailure = strpos($case, 'close-throw') !== false ? $GLOBALS['closeFailure']
            : (strpos($case, 'unlock-throw') !== false ? $GLOBALS['unlockFailure'] : $GLOBALS['failure']);
        $results[] = [$case, $result, $caught === $expectedFailure, (bool) $live, $GLOBALS['events']];
    }
}
echo json_encode($results);
PHP;
        $results = $this->pmssRunInlinePhpJson($script);
        $this->assertSame(25, count($results));
        foreach ($results as [$case, $result, $sameFailure, $live, $events]) {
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
            $this->assertSame([$expectedResult, true, false, $expected],
                [$result, $sameFailure, $live, $events], $case);
        }
    }
}
