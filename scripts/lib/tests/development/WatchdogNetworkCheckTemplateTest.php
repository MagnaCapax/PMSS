<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class WatchdogNetworkCheckTemplateTest extends TestCase
{
    public function testWatchdogHasNoLoadThresholds(): void
    {
        // ADR 0301 replaced the load-average reboot with a stuck-write test.
        $this->pmssAssertRepoFileNotContainsStrings('etc/seedbox/config/template.watchdog.conf', [
            'max-load-1 =',
            'max-load-5 =',
            'max-load-15 =',
        ]);
    }

    /** The check fails only when every target stays silent: one answer, from any of them, ends it healthy at that target. */
    public function testNetworkCheckRequiresAllTargetsToFail(): void
    {
        // The gateway, the first and the last external target answer in turn.
        foreach ([1, 2, 3] as $answering) {
            $root = $this->networkFixture();
            $this->pmssWriteRelativeFile($root, 'ping-ok-call', (string) $answering);
            $this->assertNetworkRun($root, 0, $answering);
            $this->assertFalse(file_exists($root.'/pmss-watchdog-net-fail'), 'target '.$answering);
        }
        // Silence from all of them opens the failure window.
        $root = $this->networkFixture();
        $this->assertNetworkRun($root, 245, 6);
        $this->assertTrue(file_exists($root.'/pmss-watchdog-net-fail'));
    }

    /** A failure leaves its evidence: the window opening, the pressure and traffic readings, the sustained failure and the recovery, in the rotated log before syslog. */
    public function testNetworkCheckPreservesFailureEvidence(): void
    {
        $root = $this->networkFixture();
        $log = $root.'/checkNetworkWatchdog.log';
        $this->assertNetworkRun($root, 245, 6);
        $opened = (string) file_get_contents($log);
        $this->assertTrue(preg_match('/^\S+ failure window opened; failed=3 \[\S+ \S+ \S+\] load=\[.*?\] uptime=\S+s psi_io_some_avg10=\S+ psi_cpu_some_avg10=\S+'
            .' iface=fixture0 rx_bytes=\S+ tx_bytes=\S+ probe=\d+s$/m', $opened) === 1, $opened);
        $this->assertSame(1, preg_match('/^\S+ diagnosis: /m', $opened));
        // Syslog gets the line only once the rotated file holds it: the file survives the reboot the check may end in.
        $this->assertStringContainsString('failure window opened', (string) file_get_contents($root.'/syslog.log'));
        $this->assertStringContainsString('failure window opened', explode("=== end\n", (string) file_get_contents($root.'/evidence-at-syslog'))[0]);

        // Inside the window the daemon asks every 10 s: three runs add one progress line, not three.
        unlink($root.'/pmss-watchdog-net-lastlog');
        $this->pmssWriteRelativeFile($root, 'pmss-watchdog-net-fail', (string) (time() - 100));
        foreach ([1, 2, 3] as $run) {
            $this->assertNetworkRun($root, 245, 3);
        }
        $this->assertSame(1, substr_count((string) file_get_contents($log), ' failing for '));

        // Past the threshold the sustained failure is recorded once, with the route.
        unlink($root.'/pmss-watchdog-net-lastlog');
        $this->pmssWriteRelativeFile($root, 'pmss-watchdog-net-fail', (string) (time() - 1900));
        $this->assertNetworkRun($root, 1, 6);
        $this->assertSame(1, preg_match('/SUSTAINED FAILURE 19\d\ds >= 1800s; failed=3 \[\S+ \S+ \S+\] .* route=\[default via /', (string) file_get_contents($log)));

        // The second target answers: the window closes with the targets that failed before it.
        $this->pmssWriteRelativeFile($root, 'ping-ok-call', '2');
        $this->assertNetworkRun($root, 0, 2);
        $this->assertSame(1, preg_match('/ recovered on \S+ after 19\d\ds; failed first: \[\S+\] /', (string) file_get_contents($log)));
    }

    public function testNetworkCheckFailureWindowAndRecoveryInShell(): void
    {
        $root = $this->networkFixture();
        // A stale sustained marker must not suppress the next window's evidence.
        $this->pmssWriteRelativeFile($root, 'pmss-watchdog-net-sustained', 'stale');
        $this->assertNetworkRun($root, 245, 6);
        $this->assertFalse(file_exists($root.'/pmss-watchdog-net-sustained'));
        $this->pmssWriteRelativeFile($root, 'pmss-watchdog-net-fail', (string) (time() - 1900));
        foreach ([6, 3, 3] as $calls) {
            $this->assertNetworkRun($root, 1, $calls);
        }
        $log = file_get_contents($root.'/checkNetworkWatchdog.log');
        $this->assertSame(1, substr_count($log, 'SUSTAINED FAILURE'));
        $this->pmssWriteRelativeFile($root, 'ping-exit', '0');
        $this->assertNetworkRun($root, 0, 1);
        foreach (['fail', 'lastlog', 'sustained'] as $marker) {
            $this->assertFalse(file_exists($root.'/pmss-watchdog-net-'.$marker));
        }
        // With no window open, success must not call date or write evidence.
        unlink($root.'/date-calls');
        $before = file_get_contents($root.'/checkNetworkWatchdog.log');
        $this->assertNetworkRun($root, 0, 1);
        $this->assertFalse(file_exists($root.'/date-calls'));
        $this->assertSame($before, file_get_contents($root.'/checkNetworkWatchdog.log'));
    }

    public function testNetworkCheckStopsEvidenceAtBudgetBoundary(): void
    {
        $root = $this->networkFixture();
        // The probe crosses the budget; only the original three pings may run.
        $this->pmssWriteFiles($root, ['stop-after' => '3', 'pmss-watchdog-net-fail' => (string) (time() - 1900)]);
        $this->assertNetworkRun($root, 1, 3);
        $log = file_get_contents($root.'/checkNetworkWatchdog.log');
        $this->assertStringContainsString('snapshot=skipped runtime=20s probe=20s', $log);
        $this->assertSame(1, substr_count($log, 'budget-exhausted'));
        // Only target discovery may call ip once the budget has expired.
        $this->assertSame("ip\n", file_get_contents($root.'/ip-calls'));
    }

    public function testNetworkCheckChecksBudgetBetweenDiagnosticTargets(): void
    {
        $root = $this->networkFixture();
        $this->pmssWriteRelativeFile($root, 'stop-after', '4');
        $this->assertNetworkRun($root, 245, 4);
        $log = file_get_contents($root.'/checkNetworkWatchdog.log');
        $this->assertSame(1, substr_count($log, 'budget-exhausted'));
    }

    public function testNetworkCheckSkipsEvidenceWithInvalidOrMissingUptime(): void
    {
        foreach (['invalid', ''] as $uptime) {
            $root = $this->networkFixture();
            $this->pmssWriteRelativeFile($root, 'uptime', $uptime);
            if ($uptime === '') {
                unlink($root.'/uptime');
            }
            $this->pmssWriteRelativeFile($root, 'pmss-watchdog-net-fail', 'invalid');
            $this->assertNetworkRun($root, 245, 3);
            $log = file_get_contents($root.'/checkNetworkWatchdog.log');
            $this->assertStringContainsString('snapshot=skipped runtime=?s probe=?s', $log);
            $this->assertSame(1, substr_count($log, 'budget-exhausted'));
        }
    }

    /** Sandbox all writes and commands that could contact the network or syslog. */
    private function networkFixture(): string
    {
        $root = $this->pmssMakeTempDir('pmss-watchdog-network-');
        $template = $this->pmssReadRepoFile('etc/seedbox/config/template.watchdog.network-check.sh');
        $this->pmssWriteFiles($root, [
            'check.sh' => str_replace(['/run/', '/var/log/pmss', '/proc/uptime'], [$root.'/', $root, $root.'/uptime'], $template),
            'uptime' => "100.00 0\n", 'ping-exit' => '1', 'stop-after' => '0', 'ping-ok-call' => '0',
        ]);
        $prefix = "#!/bin/sh\nroot=".escapeshellarg($root)."\n";
        $this->pmssWriteExecutableFiles($root.'/bin', ['ping' => $prefix.<<<'SH'
read -r count <"$root/ping-calls"
count=$((count + 1))
echo "$count" >"$root/ping-calls"
read -r stop_after <"$root/stop-after"
if [ "$count" -eq "$stop_after" ]; then echo '120.00 0' >"$root/uptime"; fi
read -r ok_call <"$root/ping-ok-call"
if [ "$count" -eq "$ok_call" ]; then echo 'stub ping'; exit 0; fi
read -r status <"$root/ping-exit"
echo 'stub ping'
exit "$status"
SH,
            'ip' => $prefix."echo ip >>\"\$root/ip-calls\"\necho 'default via 192.0.2.1 dev fixture0'\n",
            'logger' => $prefix."printf '%s\\n' \"\$*\" >>\"\$root/syslog.log\"\n{ cat \"\$root/checkNetworkWatchdog.log\"; echo '=== end'; } >>\"\$root/evidence-at-syslog\" 2>/dev/null\nexit 0\n",
            'date' => $prefix."echo date >>\"\$root/date-calls\"\nexec /bin/date \"\$@\"\n"]);
        return $root;
    }

    /** Run the real template under sh, preserving its watchdog exit status. */
    private function assertNetworkRun(string $root, int $expectedExit, int $expectedPings): void
    {
        $this->pmssWriteRelativeFile($root, 'ping-calls', '0');
        $command = 'PATH='.escapeshellarg($root.'/bin:/usr/bin:/bin').' sh '.escapeshellarg($root.'/check.sh').' 2>&1';
        $result = $this->pmssExecShellCommand($command, [], '');
        $this->assertSame($expectedExit, $result['rc'], $result['output']);
        $this->assertSame($expectedPings, (int) file_get_contents($root.'/ping-calls'));
    }

}
