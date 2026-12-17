<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class UpdateBootstrapLockReleaseTest extends TestCase
{
    /** The bootstrap and phase two lock the same file, which lives in the state directory and not under the volatile /var/run. */
    public function testBootstrapAndPhase2ShareTheStateDirectoryLockPath(): void
    {
        $bootstrap = $this->pmssExecInlinePhp('require '.var_export(dirname(__DIR__).'/common/updateBootstrapShim.php', true).'; echo PMSS_UPDATE_LOCK_FILE;', $this->pmssTestModeEnv());
        $this->assertSame(0, $bootstrap['rc'], $bootstrap['output']);

        // Phase two defines its lock path through the runtime's default-constant helper; run that statement of its script.
        $this->assertSame(1, preg_match('/^pmssConstantDefaultsDefine\(\[.*?\]\);$/ms', $this->pmssReadRepoFile('scripts/util/update-step2.php'), $defaults));
        $phase2 = $this->pmssExecInlinePhp('require '.var_export(dirname(__DIR__, 2).'/runtime/config.php', true).'; '.$defaults[0].' echo PMSS_UPDATE_LOCK_FILE;');
        $this->assertSame(0, $phase2['rc'], $phase2['output']);

        $this->assertSame(['/var/lib/pmss/update.lock', '/var/lib/pmss/update.lock'], [$bootstrap['output'], $phase2['output']]);
    }

    public function testBootstrapLockAcquisitionIsBoundedAndNonBlocking(): void
    {
        $shim = var_export(dirname(__DIR__).'/common/updateBootstrapShim.php', true);
        // The wait bound is shortened to one second; the updater's own constants are defined first, so its own definitions are ignored.
        $this->assertLockWaitIsBounded('error_reporting(0); define("PMSS_UPDATE_LOCK_MAX_WAIT_SECONDS", 1); define("PMSS_UPDATE_LOCK_RETRY_SECONDS", 1);'
            .' define("PMSS_UPDATE_LOCK_FILE", %LOCK%); require '.$shim.'; error_reporting(E_ALL); pmssAcquireUpdateLock(); echo "ACQUIRED";', 'Update lock busy after 1s; skipping this run');
    }

    public function testPhase2StandaloneLockAcquisitionIsBoundedAndNonBlocking(): void
    {
        // The real phase-2 function, taken out of its script (which needs root to load), runs against the same kind of held lock.
        $source = $this->pmssReadRepoFile('scripts/util/update-step2.php');
        $this->assertSame(1, preg_match('/^function pmssUpdateStep2AcquireUpdateLock\(\): void\n\{.*?^\}$/ms', $source, $match));
        $this->assertLockWaitIsBounded('error_reporting(0); define("PMSS_UPDATE_LOCK_MAX_WAIT_SECONDS", 1); define("PMSS_UPDATE_LOCK_RETRY_SECONDS", 1);'
            .' define("PMSS_UPDATE_LOCK_ENV", "PMSS_UPDATE_LOCK_HELD"); define("PMSS_UPDATE_LOCK_FILE", %LOCK%);'
            .' require_once '.var_export(dirname(__DIR__, 2).'/runtime.php', true).'; require_once '.var_export(dirname(__DIR__, 2).'/update/logging.php', true).';'
            .' eval('.var_export($match[0], true).'); error_reporting(E_ALL); pmssUpdateStep2AcquireUpdateLock(); echo "ACQUIRED";',
            'update-step2 lock busy after 1s; skipping standalone phase-2 run');
    }

    /** With another process holding the lock the run gives up within its bound; with the lock free it acquires. */
    private function assertLockWaitIsBounded(string $script, string $busyMessage): void
    {
        $lock = $this->pmssMakeTempFile('pmss-update-lock-');
        $holder = proc_open('exec '.$this->pmssBuildInlinePhpCommand('$h = fopen('.var_export($lock, true).', "c"); flock($h, LOCK_EX); echo "held\n"; sleep(8);'),
            [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $this->assertTrue(is_resource($holder), 'lock holder must start');
        try {
            $this->assertSame("held\n", fgets($pipes[1]), 'the other process holds the lock');
            $started = microtime(true);
            $busy = $this->pmssExecShellCommand('timeout --kill-after=5 20 '.$this->pmssBuildInlinePhpCommand(str_replace('%LOCK%', var_export($lock, true), $script)));
            $elapsed = microtime(true) - $started;
        } finally {
            proc_terminate($holder);
            fclose($pipes[1]);
            proc_close($holder);
        }
        $this->assertSame(0, $busy['rc'], 'a busy lock ends the run quietly: '.$busy['output']);
        $this->assertStringContainsString($busyMessage, $busy['output']);
        $this->assertStringNotContainsString('ACQUIRED', $busy['output']);
        $this->assertTrue($elapsed < 6.0, 'the wait is bounded, not for the holder: '.round($elapsed, 1).'s');

        $free = $this->pmssExecShellCommand('timeout --kill-after=5 20 '.$this->pmssBuildInlinePhpCommand(str_replace('%LOCK%', var_export($lock, true), $script)));
        $this->assertStringContainsString('ACQUIRED', $free['output'], 'a free lock is acquired');
    }
    public function testReleaseUpdateLockDoesNotDependOnRuntimeHelper(): void
    {
        $result = $this->pmssExecInlinePhp(
            'require '.var_export(dirname(__DIR__).'/common/updateBootstrapShim.php', true).'; '
            .'$path = '.var_export($this->pmssMakeTempFile('pmss-lock-'), true).'; '
            .'$handle = fopen($path, "c+"); '
            .'$GLOBALS["PMSS_UPDATE_LOCK_HANDLE"] = $handle; '
            .'putenv("PMSS_UPDATE_LOCK_HELD=1"); '
            .'pmssReleaseUpdateLock(); '
            .'echo json_encode(['
            .'"env" => getenv("PMSS_UPDATE_LOCK_HELD"), '
            .'"handle_defined" => isset($GLOBALS["PMSS_UPDATE_LOCK_HANDLE"]), '
            .'"handle_is_resource" => is_resource($handle)'
            .']);', $this->pmssTestModeEnv());

        $this->assertEquals(0, $result['rc'], 'pmssReleaseUpdateLock should complete without fatal shutdown errors');
        $payload = $this->pmssDecodeJsonArray($result['output']);
        $this->assertEquals(false, $payload['env'], 'pmssReleaseUpdateLock should clear the held-lock environment flag');
        $this->assertFalse($payload['handle_defined'], 'pmssReleaseUpdateLock should clear the global lock handle');
        $this->assertFalse($payload['handle_is_resource'], 'pmssReleaseUpdateLock should close the lock handle directly');
    }

    public function testBootstrapExportsHeldLockFdClosePrefix(): void
    {
        $result = $this->pmssExecInlinePhp(
            'require '.var_export(dirname(__DIR__).'/common/updateBootstrapShim.php', true).'; '
            .'$path = '.var_export($this->pmssMakeTempFile('pmss-lock-'), true).'; '
            .'$handle = fopen($path, "c+"); '
            .'flock($handle, LOCK_EX); '
            .'pmssUpdateLockExportChildCloseFds($handle); '
            .'echo json_encode(['
            .'"env" => getenv("PMSS_UPDATE_LOCK_FDS"), '
            .'"prefix" => pmssUpdateLockChildClosePrefix(), '
            .'"command" => pmssShellCommandWithoutInheritedUpdateLock("printf ok")'
            .']); '
            .'fclose($handle);', $this->pmssTestModeEnv());

        $this->assertEquals(0, $result['rc'], 'bootstrap lock fd export should complete');
        $payload = $this->pmssDecodeJsonArray($result['output']);
        $this->assertTrue(is_string($payload['env']) && preg_match('/^\d+(,\d+)*$/', $payload['env']) === 1, 'Expected numeric lock fd env list');
        $this->assertStringContainsString('>&-; ', $payload['prefix']);
        $this->assertStringContainsString($payload['prefix'], $payload['command']);
    }

    public function testRuntimeShellInvocationClosesExportedUpdateLockFds(): void
    {
        $runtime = dirname(__DIR__, 3).'/lib/runtime.php';
        $result = $this->pmssExecInlinePhp(
            'putenv("PMSS_UPDATE_LOCK_FDS=0,2,003,4,9,9,1048576,1048577,invalid,-4,+8,1.5,'.PHP_INT_MAX.'0"); '
            .'require '.var_export($runtime, true).'; '
            .'echo pmssCommandBashInvocation("printf ok");',
            $this->pmssTestModeEnv());

        $this->assertEquals(0, $result['rc'], 'runtime shell invocation should complete');
        $this->assertStringContainsAllStrings(['exec 3>&- 4>&- 9>&- 1048576>&-; ', 'printf ok'], $result['output']);
    }

    public function testRuntimeLockFdListRejectsUnsafeFdRootFailSoft(): void
    {
        $runtime = dirname(__DIR__, 3).'/lib/runtime.php';
        $result = $this->pmssExecInlinePhp(
            'require '.var_export($runtime, true).'; '
            .'$path = '.var_export($this->pmssMakeTempFile('pmss-lock-'), true).'; '
            .'$handle = fopen($path, "c+"); '
            .'echo json_encode(['
            .'"empty" => pmssLockHandleFdList($handle, ""), '
            .'"nul" => pmssLockHandleFdList($handle, "/tmp".chr(0)."fd")'
            .']); '
            .'fclose($handle);',
            $this->pmssTestModeEnv());

        $this->assertEquals(0, $result['rc'], 'runtime lock fd scan should reject unsafe roots without warnings');
        $payload = $this->pmssDecodeJsonArray($result['output']);
        $this->pmssAssertArraySubsetSame(['empty' => [], 'nul' => []], $payload);
    }

    public function testRuntimeLockReleaseIgnoresInvalidHandleFailSoft(): void
    {
        $runtime = dirname(__DIR__, 3).'/lib/runtime.php';
        $result = $this->pmssExecInlinePhp(
            'require '.var_export($runtime, true).'; '
            .'pmssLockHandleRelease(false); '
            .'echo "ok";',
            $this->pmssTestModeEnv());

        $this->assertEquals(0, $result['rc'], 'runtime lock release should tolerate invalid handles');
        $this->assertSame('ok', trim($result['output']));
    }

    public function testPhase2ExportsAndClearsLockFdList(): void
    {
        // A rescue command started while the update lock is held must not inherit the lock: it outlives the update.
        $lock = $this->pmssMakeTempFile('pmss-update-lock-');
        $result = $this->pmssRunInlinePhpJson('require_once '.var_export(dirname(__DIR__, 2).'/runtime.php', true).'; require_once '.var_export(dirname(__DIR__, 2).'/update/logging.php', true)
            .'; require_once '.var_export(dirname(__DIR__, 2).'/update/runtime/shutdown.php', true).';'
            .' $held = fopen('.var_export($lock, true).', "c"); flock($held, LOCK_EX | LOCK_NB); pmssLockHandleExportChildCloseFds($held);'
            .' $rc = pmssUpdateStep2RunRescueCommand("fixture_rescue", "fixture", "sleep 3 >/dev/null 2>&1 &");'
            .' fclose($held); $other = fopen('.var_export($lock, true).', "c");'
            .' echo json_encode(["rc" => $rc, "free" => flock($other, LOCK_EX | LOCK_NB)]);', $this->pmssTestModeEnv(), '2>/dev/null');

        $this->assertSame(0, $result['rc']);
        $this->assertTrue($result['free'], 'the background rescue child does not keep the update lock open');
    }
    public function testReleaseUpdateLockIsSafeWhenHandleAlreadyMissing(): void
    {
        $result = $this->pmssExecInlinePhp(
            'require '.var_export(dirname(__DIR__).'/common/updateBootstrapShim.php', true).'; '
            .'putenv("PMSS_UPDATE_LOCK_HELD=1"); '
            .'pmssReleaseUpdateLock(); '
            .'echo json_encode(['
            .'"env" => getenv("PMSS_UPDATE_LOCK_HELD"), '
            .'"handle_defined" => isset($GLOBALS["PMSS_UPDATE_LOCK_HANDLE"])'
            .']);', $this->pmssTestModeEnv());

        $this->assertEquals(0, $result['rc'], 'pmssReleaseUpdateLock should tolerate a missing handle');
        $payload = $this->pmssDecodeJsonArray($result['output']);
        $this->assertEquals(false, $payload['env'], 'pmssReleaseUpdateLock should still clear the held-lock environment flag');
        $this->assertFalse($payload['handle_defined'], 'pmssReleaseUpdateLock should leave no global handle behind');
    }
}
