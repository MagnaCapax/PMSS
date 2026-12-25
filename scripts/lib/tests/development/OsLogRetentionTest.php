<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';

/** Kernel and system logs reach at least 30 days of history: ADR 0390, #1457. */
class OsLogRetentionTest extends LibraryFixtureTestCase
{
    /** Day markers of an already rotated chain: day-1 is plain (delaycompress), day-2 to day-$generations are gzip. */
    private function writeChain(string $dir, string $name, int $generations): void
    {
        file_put_contents($dir.'/'.$name, 'day-0');
        file_put_contents($dir.'/'.$name.'.1', 'day-1');
        for ($day = 2; $day <= $generations; $day++) {
            file_put_contents($dir.'/'.$name.'.'.$day.'.gz', gzencode('day-'.$day));
        }
    }

    /** Content of one rotated generation, whether it is plain or gzip; null when it is gone. */
    private function generation(string $dir, string $name, int $number): ?string
    {
        foreach ([$dir.'/'.$name.'.'.$number.'.gz', $dir.'/'.$name.'.'.$number] as $path) {
            if (is_file($path)) {
                $raw = (string) file_get_contents($path);
                return substr($path, -3) === '.gz' ? (string) gzdecode($raw) : $raw;
            }
        }
        return null;
    }

    public function testKernelAndSystemLogsKeepThirtyDaysOfHistoryAfterTheNextRotation(): void
    {
        // Debian keeps logrotate in /usr/sbin, which an unprivileged test account's PATH may omit.
        $logrotate = is_executable('/usr/sbin/logrotate') ? '/usr/sbin/logrotate' : '';
        if ($logrotate === '' && $this->pmssExecShellCommand('command -v logrotate')['rc'] === 0) {
            $logrotate = 'logrotate';
        }
        if ($logrotate === '' || !function_exists('gzdecode')) {
            throw new SkipTest('requires logrotate and zlib');
        }
        $dir = $this->pmssMakeTempDir('pmss-os-log-retention-');
        // The shipped template, with the log directory moved into the fixture and the rsyslog reopen hook made a no-op.
        $config = str_replace(['/var/log/', '/usr/lib/rsyslog/rsyslog-rotate'], [$dir.'/', 'true'],
            $this->pmssReadRepoFile('etc/seedbox/config/template.logrotate.rsyslog'));
        file_put_contents($dir.'/logrotate.conf', $config);
        file_put_contents($dir.'/state', "logrotate state -- version 2\n");
        // 35 daily generations exist already: the operator's floor is 30 days.
        foreach (['syslog', 'kern.log'] as $name) {
            $this->writeChain($dir, $name, 35);
        }

        // One more day passes: logrotate is forced, as the daily timer does at midnight.
        $run = $this->pmssExecShellCommand($logrotate.' -f -s '.escapeshellarg($dir.'/state').' '.escapeshellarg($dir.'/logrotate.conf'));
        $this->assertSame(0, $run['rc'], $run['output']);

        foreach (['syslog', 'kern.log'] as $name) {
            // The log that was 30 days old before the run is still readable after it.
            $this->assertSame('day-30', $this->generation($dir, $name, 31), $name.': the 30-day-old log must survive the next rotation');
            // The history runs to 35 days, and only the 36th day is dropped.
            $this->assertSame('day-34', $this->generation($dir, $name, 35), $name.': the 35th generation holds the former 34th day');
            $this->assertSame(null, $this->generation($dir, $name, 36), $name.': nothing older than 35 generations is kept');
            $this->assertSame('day-0', $this->generation($dir, $name, 1), $name.': the live log rotates to generation 1');
        }
    }
}
