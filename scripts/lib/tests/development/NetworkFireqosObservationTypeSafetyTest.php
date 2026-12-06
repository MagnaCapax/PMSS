<?php
/** Guard FireQOS UID/cap observation types in scripts/lib/network/fireqos.php without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/network/fireqos.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

class NetworkFireqosObservationTypeSafetyTest extends TestCase
{
    public function testNonTextObservationsKeepFallbacksWithoutConversionOrConsumption(): void
    {
        $script = $this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('1001', static function ($containers) {
    $rows = [];
    foreach (array_merge([null, false, true, 0, 1, -1, 1.5, INF, NAN], array_values($containers)) as $value) {
        $rows[] = [capsObserve($value, '25'), capsObserve('1001', $value)];
    }
    return $rows;
}));
PHP;
        $later = ['fixtur02' => ['uid' => 1002, 'cap' => null]];
        $fallback = ['fixtur01' => ['uid' => 1001, 'cap' => 90]] + $later;
        $this->assertSame([array_fill(0, 18, [[$later, $this->events(false)], [$fallback, $this->events()]]),
            true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    public function testTextObservationsRetainDecimalBoundsAndRawByteValidation(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([['1001', '25'], [" \t001001\r\n", " \t0025\r\n"], ['0', '1'],
    [(string) PHP_INT_MAX, (string) PHP_INT_MAX], ['1001', ''],
    ['1001', "25\0"], ['1001', (string) PHP_INT_MAX.'0'], ["1001\0", '25']] as [$uid, $cap]) {
    $rows[] = capsObserve($uid, $cap);
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ([[1001, 25], [1001, 25], [0, 1], [PHP_INT_MAX, PHP_INT_MAX],
            [1001, 90], [1001, 90], [1001, 90], [null, null]] as [$uid, $cap]) {
            $caps = $uid === null ? [] : ['fixtur01' => ['uid' => $uid, 'cap' => $cap]];
            $expected[] = [$caps + ['fixtur02' => ['uid' => 1002, 'cap' => null]], $this->events($uid !== null)];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Pin command bytes, refusal order and the verified marker's owner/read bound. */
    private function events(bool $firstUidValid = true): array
    {
        $events = [['uid', "id -u 'fixtur01' 2>/dev/null"]];
        if ($firstUidValid) {
            $events[] = ['marker', '/fixture/state/fixtur01.enabled'];
            $events[] = ['read', '/fixture/state/fixtur01.enabled', 0, 32];
        }
        return array_merge($events, [['uid', "id -u 'fixtur02' 2>/dev/null"],
            ['marker', '/fixture/state/fixtur02.enabled']]);
    }

    /** Intercept acquisition beside the real cap resolver; promote all warnings to exceptions. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('FireqosObservationTypeFixture', ['observe', 'operationObserve'])
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/network/fireqos.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function pmssResolvePathFromEnv($key, $default) { return '/fixture/state'; }
function shell_exec($command) { return observe(['uid', $command], array_shift($GLOBALS['uids']), 'uid'); }
function is_file($path) { return observe(['marker', $path], $path === '/fixture/state/fixtur01.enabled', 'marker'); }
function pmssTestModeEnabled() { return false; }
function pmssReadRegularFileContentsVerified($path, $owner, $limit) {
    return observe(['read', $path, $owner, $limit], $GLOBALS['cap'], 'read');
}
function capsObserve($uid, $cap) {
    $GLOBALS['uids'] = [$uid, "1002\n"];
    $GLOBALS['cap'] = $cap;
    return operationObserve(__NAMESPACE__.'\\networkFireqosUserCaps',
        [['throttle' => ['max' => 90]], ['fixtur01', 'fixtur02']]);
}
set_error_handler(static function ($severity, $message) { throw new \ErrorException($message, 0, $severity); });
PHP;
        return $script.\pmssTestingFunctionExport('networkFireqosUserCaps', 'FireqosObservationTypeFixture');
    }
}
