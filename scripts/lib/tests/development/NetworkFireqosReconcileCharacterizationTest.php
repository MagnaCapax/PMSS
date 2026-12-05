<?php
/** Lock scripts/lib/network/fireqosReconcile.php diagnostics, rebuild bytes and verification. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/network/fireqos.php';
require_once dirname(__DIR__, 2).'/testing/filesystem.php';

class NetworkFireqosReconcileCharacterizationTest extends TestCase
{
    public function testCronDelegatesAfterAccountThrottleReconciliation(): void
    {
        $this->pmssAssertRepoFileContainsOrderedStrings('scripts/cron/trafficLimits.php', [
            'pmssTrafficLimitThrottleOrphanReconcile(', 'networkFireqosReconcile($networkConfig, $users);',
        ]);
    }

    private function reconcile(bool $binary, array $reads, int $rc = 0): array
    {
        $script = 'namespace FireqosReconcileFixture; require '.var_export($this->pmssRepoPath('scripts/lib/network/fireqos.php'), true).';';
        $script .= <<<'PHP'
$GLOBALS['case'] = json_decode(getenv('PMSS_TEST_FIREQOS_CASE'), true);
$GLOBALS['trace'] = [];
function pmssCommandPath($binary) { $GLOBALS['trace'][] = ['binary', $binary]; return $GLOBALS['case']['binary'] ? '/fixture/fireqos' : ''; }
function networkFireqosUserCaps($config, $users) {
    $GLOBALS['trace'][] = ['caps', $config, $users];
    return ['fixtur02' => ['uid' => 1002, 'cap' => null], 'fixtur01' => ['uid' => 1001, 'cap' => 25]];
}
function pmssResolvePathFromEnv($key, $default) { $GLOBALS['trace'][] = ['path', $key, $default]; return '/fixture/policy'; }
function file_get_contents($path) { $GLOBALS['trace'][] = ['read', $path]; return array_shift($GLOBALS['case']['reads']); }
function pmssLogFormatTimestampedLine($message) { return $message."\n"; }
function exec($command, &$output, &$rc) { $GLOBALS['trace'][] = ['exec', $command]; $rc = $GLOBALS['case']['rc']; }
PHP;
        $script .= \pmssTestingFunctionExports(['networkFireqosReconcile', 'networkFireqosCapChanges',
            'networkFireqosRenderedUserCaps', 'networkFireqosNeedsApply'], 'FireqosReconcileFixture');
        $script .= <<<'PHP'
ob_start();
networkFireqosReconcile(['throttle' => ['max' => 90]], ['fixtur01', 'fixtur02']);
$output = ob_get_clean();
echo json_encode([$output, $GLOBALS['trace'], $GLOBALS['case']['reads']]);
PHP;
        return $this->pmssRunInlinePhpJson($script, ['PMSS_TEST_FIREQOS_CASE' => json_encode(
            ['binary' => $binary, 'reads' => $reads, 'rc' => $rc])]);
    }

    public function testDriftAndPostRebuildVerification(): void
    {
        $converged = "class group users\nclass fixtur01 ceil 25Mbit\nclass fixtur02\nclass group end\n";
        $changed = "class group users\nclass fixtur01 ceil 50Mbit\nclass fixtur03\nclass group end\n";
        $command = 'timeout --kill-after=30 300 /scripts/util/setupNetwork.php >> /var/log/pmss/setupNetwork.log 2>&1';
        $prefix = [['binary', 'fireqos'], ['caps', ['throttle' => ['max' => 90]], ['fixtur01', 'fixtur02']],
            ['path', 'PMSS_FIREQOS_CONFIG_PATH', '/etc/seedbox/config/fireqos.conf'], ['read', '/fixture/policy']];
        foreach ([
            [false, [false], 0, ''],
            [true, [$converged], 0, ''],
            [true, [false, $converged], 0, "FireQOS drift: fixtur02: added, fixtur01: added, users group missing or unreadable\nsetupNetwork exit 0\nverify ok\n"],
            [true, [$changed, $converged], 7, "FireQOS drift: fixtur02: added, fixtur01: 50->25, fixtur03: removed\nsetupNetwork exit 7\nverify ok\n"],
            [true, [$changed, false], 7, "FireQOS drift: fixtur02: added, fixtur01: 50->25, fixtur03: removed\nsetupNetwork exit 7\nverify mismatch\n"],
            [true, ['class group users', $changed], 0, "FireQOS drift: fixtur02: added, fixtur01: added, users group missing or unreadable\nsetupNetwork exit 0\nverify mismatch\n"],
        ] as [$binary, $reads, $rc, $expected]) {
            [$output, $trace, $remaining] = $this->reconcile($binary, $reads, $rc);
            $this->assertSame($expected, $output);
            $events = $binary ? $prefix : [['binary', 'fireqos']];
            if ($expected !== '') $events = array_merge($events, [['exec', $command], ['read', '/fixture/policy']]);
            $this->assertSame($events, $trace);
            $this->assertSame($binary ? [] : $reads, $remaining);
        }
    }

    public function testAppliedStateRetainsFirstGroupAndLastDuplicateCap(): void
    {
        foreach ([
            ['', null],
            ["class group users\nclass fixtur01\n", null],
            ["class group users\nclass group end\n", []],
            ["class group users\nclass fixtur01 ceil 25Mbit\nclass fixtur01\nclass group end\n", ['fixtur01' => null]],
            ["class group users\nclass fixtur01 ceil 0Mbit\nclass group end\nclass group users\nclass fixtur02\nclass group end", ['fixtur01' => 0]],
            ["class group users\nclass fixtur01 ceil 99999999999999999999999999999Mbit\nclass group end", null],
        ] as [$text, $expected]) {
            $this->assertSame($expected, \networkFireqosRenderedUserCaps($text));
        }
    }

    public function testCapDiagnosticsRetainStrictDifferencesAndNulls(): void
    {
        $this->assertSame('fixtur01: 25->none, fixtur02: none->0, fixtur03: removed',
            \networkFireqosCapChanges(['fixtur01' => null, 'fixtur02' => 0],
                ['fixtur03' => 50, 'fixtur02' => null, 'fixtur01' => 25]));
        $this->assertSame('users group missing or unreadable', \networkFireqosCapChanges([], null));
        $this->assertSame('', \networkFireqosCapChanges([], []));
        $this->assertSame('fixtur01: 25->25', \networkFireqosCapChanges(['fixtur01' => 25], ['fixtur01' => '25']));
        $this->assertFalse(\networkFireqosNeedsApply(['fixtur01' => 25], ['fixtur01' => '25']));
    }
}
