<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/** Keep cron setup's systemd reload ahead of the final direct BFQ restore. */
class cgroupBfqUpdateFinalRestoreTest extends TestCase
{
    /** The final BFQ restore runs after the root cron refresh, whose reload can overwrite it, and before the update is marked complete. */
    public function testFinalRestoreFollowsRootCronSetupBeforeCompletion(): void
    {
        // The closing statements of update-step2.php run with a recorder for each step, so no updater or cgroup is touched.
        $source = $this->pmssReadRepoFile('scripts/util/update-step2.php');
        $this->assertSame(1, preg_match("~\n(pmssRunProfiledCallable\('Ensuring cron service is active before root cron restore'.*?\n)\n// Account tasks that kept~s", $source, $match));
        $script = <<<'PHP'
namespace Step2FinalFixture;
$GLOBALS['events'] = [];
function pmssRunProfiledCallable($label) { $GLOBALS['events'][] = $label; }
function runStep($label, $command) { $GLOBALS['events'][] = $label.(isset($GLOBALS['pmssRootCronRestored']) ? ' [root cron restored]' : ''); }
function pmssWriteManagedPathFile($path) { $GLOBALS['events'][] = 'wrote '.$path; return true; }
function pmssWriteCompletedVersionMarker() { $GLOBALS['events'][] = 'wrote version marker'; }
PHP;
        $script .= 'eval('.var_export('namespace Step2FinalFixture;'.$match[1], true).'); echo json_encode($GLOBALS["events"]);';
        $this->assertSame(['Ensuring cron service is active before root cron restore', 'Ensuring weekly TRIM timer', 'Restoring direct BFQ weights before root cron restore',
            'Refreshing root cron configuration', 'Restoring direct BFQ weights after root cron restore [root cron restored]', 'wrote /var/run/pmss/updated', 'wrote version marker'],
            $this->pmssRunInlinePhpJson($script));
    }
}
