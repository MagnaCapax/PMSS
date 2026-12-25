<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/**
 * Delivery of #1448: the short read-cap passes (cgroupIopsLimitApply.php --demand) run only because entries in
 * etc/seedbox/config/root.cron start them. DynamicIopsDemandTest calls the pass itself; this test reads the
 * shipped table the way cron does and runs every recurring entry that starts the script on a bench (stubs for the
 * script and for sleep, host paths redirected into a private directory). It checks what cron would do: when each
 * entry starts inside an hour (its schedule fields plus its own sleep), which arguments the script gets, and that a
 * start waits for /etc/cron.d/pmss (an update removes that file while it runs).
 *
 * The cadence the fix chose: the full pass every five minutes, the demand checks 100 and 200 seconds after it.
 */
final class RootCronIopsDemandCadenceTest extends TestCase
{
    private const SCRIPT = '/scripts/cron/cgroupIopsLimitApply.php';
    private const GATE = '/etc/cron.d/pmss';
    private const LOG = '/var/log/pmss/cgroupIopsLimitApply.log';
    private const CYCLE = 300;
    private const HOUR = 3600;

    /**
     * Recurring root.cron entries that start the script, with the minutes of the hour they select.
     *
     * @return array<int, array{line: string, minutes: int[], command: string}>
     */
    private function applyEntries(): array
    {
        $entries = [];
        foreach (explode("\n", $this->pmssReadRepoFile('etc/seedbox/config/root.cron')) as $line) {
            // cron.d format: minute hour day month weekday user command. Comments and @reboot rows are not a cadence.
            if (preg_match('/^\s*#/', $line) === 1
                || preg_match('/^(\S+)\s+(\S+)\s+(\S+)\s+(\S+)\s+(\S+)\s+root\s+(.+)$/', $line, $m) !== 1
                || strpos($m[6], self::SCRIPT) === false) {
                continue;
            }
            // Every hour of every day, so the cadence is the minute field plus the sleep.
            $this->assertSame(['*', '*', '*', '*'], array_values(array_slice($m, 2, 4)), 'entry must run every hour of every day: '.$line);
            $entries[] = ['line' => $line, 'minutes' => $this->minutesOf($m[1]), 'command' => $m[6]];
        }
        return $entries;
    }

    /**
     * Minutes of the hour a cron minute field selects: *, N, A-B, a step on * or A-B, and comma lists of those.
     *
     * @return int[]
     */
    private function minutesOf(string $field): array
    {
        $minutes = [];
        foreach (explode(',', $field) as $part) {
            $this->assertSame(1, preg_match('~^(\*|\d+(?:-\d+)?)(?:/(\d+))?$~', $part, $m), 'unsupported minute field: '.$field);
            $bounds = $m[1] === '*' ? [0, 59] : explode('-', $m[1]);
            $from = (int) $bounds[0];
            $to = (int) end($bounds);
            $step = isset($m[2]) ? (int) $m[2] : 1;
            $this->assertTrue($step >= 1 && $from <= $to && $to <= 59, 'minute field out of range: '.$field);
            for ($minute = $from; $minute <= $to; $minute += $step) {
                $minutes[] = $minute;
            }
        }
        $minutes = array_values(array_unique($minutes));
        sort($minutes);
        return $minutes;
    }

    /**
     * Run one cron command on a bench: the script and sleep are stubs, and the gate file, script and log of the
     * host are replaced by paths in a private directory. The sleep stub records the wait and never waits.
     *
     * @return array{calls: string[], sleep: int, log: string, output: string, rc: int}
     */
    private function runEntry(string $command, bool $gateExists): array
    {
        $dir = $this->pmssMakeTempDir('pmss-cron-iops-demand-');
        $this->pmssWriteExecutableFile($dir.'/bin/apply', "#!/bin/sh\nprintf '%s\\n' \"\$*\" >> ".escapeshellarg($dir.'/calls')."\necho out-line\necho err-line >&2\n");
        $this->pmssWriteExecutableFile($dir.'/bin/sleep', "#!/bin/sh\nprintf '%s\\n' \"\$*\" >> ".escapeshellarg($dir.'/sleeps')."\n");
        if ($gateExists) {
            $this->pmssWriteFile($dir.'/gate', "fixture\n");
        }
        $bench = strtr($command, [self::SCRIPT => $dir.'/bin/apply', self::GATE => $dir.'/gate', self::LOG => $dir.'/log']);
        // The private directory may itself sit under /var/tmp; what is left of the command must name no host path.
        $this->assertSame(0, preg_match('~/(?:etc|var|scripts|run|home)/~', str_replace($dir, '', $bench)), 'bench would touch a host path: '.$bench);

        // The root.cron header sets SHELL=/bin/bash, so cron runs the command with bash.
        $result = $this->pmssExecArgvCommand(['/bin/bash', '-c', $bench], ['PATH' => $dir.'/bin:/usr/bin:/bin']);
        $calls = $this->pmssReadFileOrEmpty($dir.'/calls');
        $sleeps = trim($this->pmssReadFileOrEmpty($dir.'/sleeps'));
        return [
            'calls' => $calls === '' ? [] : explode("\n", substr($calls, 0, -1)),
            'sleep' => $sleeps === '' ? 0 : array_sum(array_map('intval', explode("\n", $sleeps))),
            'log' => $this->pmssReadFileOrEmpty($dir.'/log'),
            'output' => $result['output'],
            'rc' => $result['rc'],
        ];
    }

    /**
     * Seconds into the hour at which cron starts the script, sorted, by the arguments the script is given.
     *
     * @return array<string, int[]>
     */
    private function startsByArguments(): array
    {
        $starts = [];
        foreach ($this->applyEntries() as $entry) {
            $run = $this->runEntry($entry['command'], true);
            $this->assertSame(1, count($run['calls']), 'an entry starts the script once per firing: '.$entry['line']);
            foreach ($entry['minutes'] as $minute) {
                $starts[$run['calls'][0]][] = ($minute * 60 + $run['sleep']) % self::HOUR;
            }
        }
        foreach (array_keys($starts) as $arguments) {
            sort($starts[$arguments]);
        }
        return $starts;
    }

    /** Seconds into the hour as mm:ss, so a failure shows the schedule that cron would keep. */
    private function clock(array $seconds): array
    {
        return array_map(static function (int $second): string {
            return sprintf('%02d:%02d', intdiv($second, 60), $second % 60);
        }, $seconds);
    }

    public function testDemandChecksStartHundredAndTwoHundredSecondsAfterEachFullPass(): void
    {
        $starts = $this->startsByArguments();
        $this->assertTrue(isset($starts['']), 'root.cron no longer starts the full cgroupIopsLimitApply.php pass on a schedule');
        $this->assertTrue(isset($starts['--demand']), 'root.cron does not start cgroupIopsLimitApply.php --demand, so the short passes of #1448 never run');

        // The full pass: the five-minute cycle, twelve evenly spaced starts an hour.
        $full = $starts[''];
        $this->assertSame(
            $this->clock(range($full[0], $full[0] + self::HOUR - self::CYCLE, self::CYCLE)),
            $this->clock($full),
            'the full pass must start every five minutes'
        );

        // The demand checks: two per cycle, 100 and 200 seconds after each full pass, and no other start.
        $expected = [];
        foreach ($full as $second) {
            $expected[] = ($second + 100) % self::HOUR;
            $expected[] = ($second + 200) % self::HOUR;
        }
        sort($expected);
        $this->assertSame(
            $this->clock($expected),
            $this->clock($starts['--demand']),
            'the --demand starts must be 100 and 200 seconds after each full pass'
        );
    }

    public function testDemandEntriesPassOnlyTheDemandFlagAndWaitForTheCronGateFile(): void
    {
        $seen = 0;
        foreach ($this->applyEntries() as $entry) {
            $open = $this->runEntry($entry['command'], true);
            if ($open['calls'] !== ['--demand']) {
                continue; // the full pass is not this test's entry
            }
            ++$seen;
            $this->assertSame(0, $open['rc'], 'entry exits 0: '.$entry['line']);
            // Output of the script goes to the shared log; nothing is left for cron mail.
            $this->assertSame('', $open['output'], 'entry leaks output past its log: '.$entry['line']);
            $this->assertSame("out-line\nerr-line\n", $open['log'], 'entry logs both streams: '.$entry['line']);

            $closed = $this->runEntry($entry['command'], false);
            $this->assertSame([], $closed['calls'], 'entry started the script without '.self::GATE.' (an update removes it): '.$entry['line']);
        }
        $this->assertTrue($seen > 0, 'root.cron has no entry that starts cgroupIopsLimitApply.php --demand');
    }
}
