<?php
/** Lock account-integrity ownership decoding, budget checks and source failure boundaries. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/accountIntegrity/report.php';

final class AccountIntegrityCollectionCharacterizationTest extends TestCase
{
    /** scripts/lib/accountIntegrity/collection.php retains the exact 32-KiB summary boundary. */
    public function testOwnershipSummaryTypesAndSizeBoundary(): void
    {
        $root = $this->pmssMakeNamedTempDir('pmss-integrity-summary-');
        $path = $root.'/summary.json';
        $pad = str_repeat('x', 32768 - 10);
        foreach ([['{}', []], ['[]', []], ['[1,2]', [1, 2]],
            ['{"checked":1}', ['checked' => 1]], ['null', ['error' => 'not_json']],
            ['true', ['error' => 'not_json']], ['"text"', ['error' => 'not_json']],
            ['', ['error' => 'not_json']], ['{broken', ['error' => 'not_json']],
            ['{"pad":"'.$pad.'"}', ['pad' => $pad]],
            ['{"pad":"'.$pad.'"} ', ['error' => 'too_large']],
            [str_repeat('x', 32770), ['error' => 'too_large']]] as [$text, $summary]) {
            $this->pmssWriteFile($path, $text);
            touch($path, 123);
            clearstatcache(true, $path);
            $this->assertSame(['found' => true, 'value' => ['mtime' => 123, 'summary' => $summary]],
                \pmssAccountIntegrityOwnershipScan($path));
        }
        $this->pmssWriteSymlinks($root, ['summary-link.json' => 'summary.json']);
        foreach ([$root.'/missing', $root, $root.'/summary-link.json'] as $absent)
            $this->assertSame(['found' => false, 'value' => null], \pmssAccountIntegrityOwnershipScan($absent));
    }

    public function testServiceBudgetIsCheckedBeforeFileAgeAndBeforeSharedReads(): void
    {
        $root = $this->pmssMakeNamedTempDir('pmss-integrity-budget-');
        $this->pmssWriteFiles($root, ['users/fixtur01.log' => '', 'users/fixtur02.log' => '']);
        touch($root.'/users/fixtur01.log', 99);
        $options = ['user_log_dir' => $root.'/users', 'shared_logs' => ['checkGui'], 'shared_log_dir' => $root];
        $calls = 0;
        $this->assertSame(['accounts' => [], 'partial' => ['users-logs', 'shared-logs', 'time-budget']],
            \pmssAccountIntegrityScanServiceLogs($options, 100, static function () use (&$calls): bool { return ++$calls === 2; }));
        $this->assertSame(2, $calls);
        $calls = 0;
        $this->assertSame(['accounts' => [], 'partial' => ['shared-logs', 'time-budget']],
            \pmssAccountIntegrityScanServiceLogs($options, 100, static function () use (&$calls): bool { return ++$calls === 3; }));
        $this->assertSame(3, $calls);
    }

    public function testAuthBudgetPrecedesCompressedRotationSkipAndReplacesEarlierPartials(): void
    {
        $root = $this->pmssMakeNamedTempDir('pmss-integrity-auth-budget-');
        $calls = 0;
        $this->assertSame(['targets' => [], 'partial' => ['auth.log', 'time-budget']],
            \pmssAccountIntegrityScanAuth(['auth_logs' => [$root.'/missing', $root.'/rotation.gz'], 'now' => 100],
                0, static function () use (&$calls): bool { return ++$calls === 2; }));
        $this->assertSame(2, $calls);
    }

    public function testBudgetCallbackFaultsPropagateUnchangedFromBothScans(): void
    {
        $root = $this->pmssMakeNamedTempDir('pmss-integrity-budget-fault-');
        $this->pmssWriteFile($root.'/fixtur01.log', '');
        foreach ([\RuntimeException::class, \Error::class] as $kind) {
            foreach (['pmssAccountIntegrityScanServiceLogs', 'pmssAccountIntegrityScanAuth'] as $scan) {
                $failure = new $kind('fixture');
                $caught = null;
                try {
                    $scan(['user_log_dir' => $root, 'shared_logs' => [], 'auth_logs' => [$root.'/auth.log']],
                        0, static function () use ($failure): bool { throw $failure; });
                } catch (\Throwable $error) { $caught = $error; }
                $this->assertSame($failure, $caught);
            }
        }
    }
}
