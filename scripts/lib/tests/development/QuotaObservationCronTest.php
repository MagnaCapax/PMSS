<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/EntrypointFixtureTestCase.php';

class QuotaObservationCronTest extends EntrypointFixtureTestCase
{
    /** Execute the cron and observer with real locks/process capture and only fixture tools/data. */
    private function runCron(bool $busy = false, bool $stamped = true, bool $hang = false, int $enabled = 0): array
    {
        $root = $this->pmssMakeTempDir('pmss-quota-cron-');
        $this->pmssEnsureDir($root.'/locks');
        $this->pmssWriteFile($root.'/fstab', "UUID=home /home ext4 usrquota,grpquota 0 0\n");
        if ($stamped) $this->pmssWriteFile($root.'/quota-recalculation.complete', 'complete');
        $this->pmssWriteExecutableFiles($root.'/bin', [
            'mountpoint' => "#!/bin/sh\nprintf 'mountpoint %s %s\\n' \"\$1\" \"\$2\" >> ".escapeshellarg($root.'/commands')."\nexit 0\n",
            'quotaon' => "#!/bin/sh\nprintf 'quotaon %s %s\\n' \"\$1\" \"\$2\" >> ".escapeshellarg($root.'/commands')
                ."\nls -l /proc/\$\$/fd > ".escapeshellarg($root.'/fds')
                ."\nprintf 'user quota on /home (/dev/md1) is ".($enabled === 2 ? 'on' : 'off')
                ."\\ngroup quota on /home (/dev/md1) is ".($enabled > 0 ? 'on' : 'off')."\\n'\n"
                .($hang ? "exec sleep 60\n" : "exit {$enabled}\n"),
        ]);
        $setup = '$GLOBALS["root"] = '.var_export($root, true).';'
            .'$GLOBALS["logs"] = $GLOBALS["probes"] = $GLOBALS["sweep"] = [];'.<<<'PHP'
class Logger {
    public function __construct($file) {}
    public function msg($message) { $GLOBALS['logs'][] = $message; }
}
function pmssStateDir() { return $GLOBALS['root']; }
function pmssFstabLinesRead($path, $log, $context) {
    return \pmssFstabLinesRead($GLOBALS['root'].'/fstab', $log, $context);
}
function pmssCommandCapture($command, $timeout, $login, $error, $launchRc) {
    $busy = false;
    $other = \pmssLockFileAcquire(\pmssRuntimeLockPath('pmss-updateQuotas.lock'), true, 'c', false, true, $busy);
    if (is_resource($other)) \pmssLockHandleRelease($other);
    $GLOBALS['probes'][] = [$timeout, $launchRc, $busy];
    return \pmssCommandCapture($command, $timeout, $login, $error, $launchRc);
}
function pmssListManagedUsers($script) {
    $GLOBALS['stampAtDiscovery'] = is_file($GLOBALS['root'].'/quota-recalculation.complete');
    return ['alice'];
}
function pmssQuotaSnapshotRefreshUser($user, $logger) { $GLOBALS['sweep'][] = $user; return true; }
putenv('PMSS_RUNTIME_LOCK_DIR='.$GLOBALS['root'].'/locks');
putenv('PMSS_TIMEOUT_FIRE_LOG='.$GLOBALS['root'].'/timeout.jsonl');
putenv('PMSS_JSON_LOG='.$GLOBALS['root'].'/events.jsonl');
putenv('PATH='.$GLOBALS['root'].'/bin:'.getenv('PATH'));
register_shutdown_function(static function () {
    clearstatcache();
    echo json_encode([
        'logs' => $GLOBALS['logs'], 'probes' => $GLOBALS['probes'], 'sweep' => $GLOBALS['sweep'],
        'stamp' => is_file($GLOBALS['root'].'/quota-recalculation.complete'),
        'stampAtDiscovery' => $GLOBALS['stampAtDiscovery'] ?? null,
        'commands' => @file_get_contents($GLOBALS['root'].'/commands'),
        'fds' => @file_get_contents($GLOBALS['root'].'/fds'),
    ]);
});
PHP;
        $script = $this->pmssLibraryFixture('QuotaCronFixture', 'scripts/lib/quota/state.php', $setup);
        if ($busy) $script .= '$held = \pmssCronLockAcquire("updateQuotas");';
        $script .= $this->pmssEntrypointFileSource('scripts/cron/updateQuotas.php', null, '/^require_once .*;\n/m');
        $result = $this->pmssExecInlinePhp($script);
        $this->assertSame(0, $result['rc'], $result['output']);
        $lines = $result['lines'];
        return $this->pmssDecodeJsonArray((string) end($lines), $result['output']);
    }

    public function testCronInvalidatesUnderItsExistingLockBeforeAccountDiscoveryAndSweep(): void
    {
        $run = $this->runCron();
        $this->assertSame([[20, 255, true], [20, 255, true]], $run['probes']);
        $this->assertSame(false, $run['stamp']);
        $this->assertSame(false, $run['stampAtDiscovery']);
        $this->assertSame(['alice'], $run['sweep']);
        $this->assertSame("quotaon -p /home\nmountpoint -q /home\n", $run['commands']);
        $this->assertStringNotContainsString('pmss-updateQuotas.lock', $run['fds']);
        $this->pmssAssertMessagesContain($run['logs'], 'next update will recount');
    }

    public function testBusyCronLockSkipsObserverAndAccountSweep(): void
    {
        $run = $this->runCron(true);
        $this->assertSame([], $run['probes']);
        $this->assertSame([], $run['sweep']);
        $this->assertSame(true, $run['stamp']);
        $this->assertSame(false, $run['commands']);
    }

    public function testHealthyCronUsesOnlyOneProbeAndStillRefreshesAccounts(): void
    {
        $run = $this->runCron(false, true, false, 2);
        $this->assertSame([[20, 255, true]], $run['probes']);
        $this->assertTrue($run['stamp']);
        $this->assertTrue($run['stampAtDiscovery']);
        $this->assertSame(['alice'], $run['sweep']);
        $this->assertSame("quotaon -p /home\n", $run['commands']);
        $this->assertSame(['Updating quota information'], $run['logs']);
        $this->assertStringNotContainsString('pmss-updateQuotas.lock', $run['fds']);
    }

    public function testMissingStampSkipsHostProbesButStillRefreshesAccounts(): void
    {
        $run = $this->runCron(false, false);
        $this->assertSame([], $run['probes']);
        $this->assertSame(false, $run['commands']);
        $this->assertSame(['alice'], $run['sweep']);
    }

    public function testHungObserverReturnsAtDeadlineAndKeepsStampDespitePartialOffOutput(): void
    {
        $start = microtime(true);
        $run = $this->runCron(false, true, true);
        $elapsed = microtime(true) - $start;
        $this->assertTrue($elapsed >= 20 && $elapsed < 45, 'A 60-second fixture must be cut short by the observer');
        $this->assertTrue($run['stamp']);
        $this->assertSame(['alice'], $run['sweep']);
        $this->pmssAssertMessagesContain($run['logs'], 'inconclusive enforcement probe');
        $this->assertStringNotContainsString('pmss-updateQuotas.lock', $run['fds']);
    }
}
