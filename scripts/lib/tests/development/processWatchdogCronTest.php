<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class ProcessWatchdogCronTest extends TestCase
{
    public function testRootCronSchedulesProcessWatchdog(): void
    {
        $this->pmssAssertRepoFileContainsAllStrings(
            'etc/seedbox/config/root.cron',
            ['/scripts/cron/processWatchdog.sh', '*/15 * * * *'],
            'root.cron is missing: '
        );
    }

    public function testProcessWatchdogScriptContainsTwoStrikeKillFlow(): void
    {
        $this->pmssAssertRepoFileContainsAllStrings(
            'scripts/cron/processWatchdog.sh',
            ['ffmpeg', 'HandBrakeCLI', 'GRACE_SECONDS', 'kill -TERM', 'kill -KILL'],
            'watchdog script is missing: '
        );
    }

    public function testProcessPidGuardRejectsGroupSelectorsAndOverflow(): void
    {
        $source = (string) file_get_contents($this->pmssRepoPath('scripts/cron/processWatchdog.sh'));
        $script = "#!/bin/bash\nset -euo pipefail\n"
            .$this->pmssExtractShellFunctions($source, ['is_numeric', 'is_process_pid'])."\n";
        $cases = [
            ['', false], ['0', false], ['000', false], ['-1', false], ['+1', false],
            ['1.0', false], ['1e3', false], [' 1', false], ['1 ', false], ["1\n", false],
            ['2147483648', false], ['4294967296', false], ['18446744073709551616', false],
            [str_repeat('9', 100), false], ['1', true], ['321', true], ['000321', true],
            ['2147483647', true], ['0002147483647', true], [str_repeat('0', 100).'1', true],
        ];
        $expected = [];
        foreach ($cases as [$pid, $valid]) {
            $script .= 'if is_process_pid '.escapeshellarg($pid).'; then echo valid; else echo invalid; fi'."\n";
            $expected[] = $valid ? 'valid' : 'invalid';
        }
        $this->assertSame(implode("\n", $expected), $this->pmssRunShellHarness($script));
    }

    public function testPidBoundaryProtectsBothWatchdogLoopsAndPreservesTwoStrikes(): void
    {
        $root = $this->pmssMakeTempDir('process-watchdog-pid-');
        // Source the real entrypoint, intercepting every signal, sleep and host probe.
        $harness = $this->pmssWriteFile($root.'/run.sh', <<<'BASH'
#!/bin/bash
kill() {
	printf '%s\n' "$*" >> "$TRACE"
	case "$1" in
	-TERM) return "$TERM_RC" ;;
	-0) return "$LIVE_RC" ;;
	esac
	return 0
}
sleep() { printf 'sleep %s\n' "$*" >> "$TRACE"; }
logger() { :; }
flock() { return 0; }
ps() { echo 'Unexpected host process read' >&2; exit 99; }
date() { if [[ "$1" == +%s ]]; then echo 1000; else echo fixture-clock; fi; }
source "$WATCHDOG_SCRIPT"
BASH
        );
        $cases = [];
        foreach (['0', '000', '-1', '+1', '1.0', '2147483648', '4294967295', '4294967296',
            '18446744073709551616', str_repeat('9', 100)] as $pid) {
            $cases[] = [$pid, '900', 0, 0, [], null];
        }
        $cases = array_merge($cases, [
            ['321', null, 0, 0, ['-0 321'], "1000\n"],
            ['321', '1', 0, 0, ['-0 321'], "1000\n"],
            ['321', '995', 0, 0, ['-0 321'], '995'],
            ['321', '900', 0, 0, ['-TERM 321', 'sleep 0', '-0 321', '-KILL 321'], null],
            ['321', '900', 1, 0, ['-TERM 321'], null],
            ['321', '900', 0, 1, ['-TERM 321', 'sleep 0', '-0 321'], null],
            ['000321', '900', 0, 0, ['-TERM 000321', 'sleep 0', '-0 000321', '-KILL 000321'], null],
            ['2147483647', '900', 0, 0,
                ['-TERM 2147483647', 'sleep 0', '-0 2147483647', '-KILL 2147483647'], null],
        ]);
        foreach ($cases as $index => [$pid, $mark, $termRc, $liveRc, $trace, $remaining]) {
            $dir = $this->pmssMakeTempDir('process-watchdog-case-');
            $state = $dir.'/state/'.$pid.'.state';
            if ($mark !== null) $this->pmssWriteFile($state, $mark);
            $source = $this->pmssWriteFile($dir.'/processes', $pid." 200 ffmpeg\n");
            $tracePath = $this->pmssWriteFile($dir.'/trace', '');
            $result = $this->pmssExecArgvCommand(['bash', $harness], [
                'WATCHDOG_SCRIPT' => $this->pmssRepoPath('scripts/cron/processWatchdog.sh'),
                'PMSS_PROCESS_WATCHDOG_STATE_DIR' => $dir.'/state',
                'PMSS_PROCESS_WATCHDOG_LOCK_PATH' => $dir.'/lock',
                'PMSS_PROCESS_WATCHDOG_PS_SOURCE' => $source,
                'PMSS_PROCESS_WATCHDOG_MAX_AGE_SECONDS' => '100',
                'PMSS_PROCESS_WATCHDOG_GRACE_SECONDS' => '10',
                'PMSS_PROCESS_WATCHDOG_KILL_WAIT_SECONDS' => '0',
                'TRACE' => $tracePath, 'TERM_RC' => (string) $termRc, 'LIVE_RC' => (string) $liveRc,
            ]);
            $this->assertSame(0, $result['rc'], $result['output']);
            $this->assertSame($trace === [] ? '' : implode("\n", $trace)."\n",
                file_get_contents($tracePath), 'signal trace case '.$index);
            $this->assertSame($remaining, is_file($state) ? file_get_contents($state) : null,
                'strike state case '.$index);
        }
    }
}
