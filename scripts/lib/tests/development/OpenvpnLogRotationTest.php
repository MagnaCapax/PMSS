<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';

/** The OpenVPN server log is rotated, kept 35 daily generations and bounded: ADR 0409. Runs the shipped template through real logrotate. */
class OpenvpnLogRotationTest extends LibraryFixtureTestCase
{
    private const TEMPLATE = 'etc/seedbox/config/template.logrotate.openvpn';

    /** The logrotate command the fixture runs, set by fixture(). */
    private $logrotate = '';

    /** Fixture directory holding logrotate.conf (the shipped template, /var/log moved into the fixture), its state file and openvpn/. */
    private function fixture(bool $withLogDirectory = true): string
    {
        // Debian keeps logrotate in /usr/sbin, which an unprivileged test account's PATH may omit.
        $this->logrotate = is_executable('/usr/sbin/logrotate') ? '/usr/sbin/logrotate' : '';
        if ($this->logrotate === '' && $this->pmssExecShellCommand('command -v logrotate')['rc'] === 0) {
            $this->logrotate = 'logrotate';
        }
        if ($this->logrotate === '' || !function_exists('gzdecode')) {
            throw new SkipTest('requires logrotate and zlib');
        }
        $dir = $this->pmssMakeTempDir('pmss-openvpn-log-rotation-');
        file_put_contents($dir.'/logrotate.conf', str_replace('/var/log/', $dir.'/', $this->pmssReadRepoFile(self::TEMPLATE)));
        file_put_contents($dir.'/state', "logrotate state -- version 2\n");
        chmod($dir.'/state', 0600); // logrotate warns about a world-readable state file
        if ($withLogDirectory) {
            mkdir($dir.'/openvpn', 0755);
        }
        return $dir;
    }

    /** Run logrotate on the fixture; $flags are logrotate options such as -f or -d. */
    private function rotate(string $dir, string $flags): array
    {
        return $this->pmssExecShellCommand($this->logrotate.' '.$flags.' -s '.escapeshellarg($dir.'/state').' '.escapeshellarg($dir.'/logrotate.conf'));
    }

    /** Content of one rotated generation, plain or gzip; null when it is gone. */
    private function generation(string $log, int $number): ?string
    {
        foreach ([$log.'.'.$number.'.gz', $log.'.'.$number] as $path) {
            if (is_file($path)) {
                $raw = (string) file_get_contents($path);
                return substr($path, -3) === '.gz' ? (string) gzdecode($raw) : $raw;
            }
        }
        return null;
    }

    public function testShippedPolicyParsesAndFindsTheServerLog(): void
    {
        $dir = $this->fixture();
        file_put_contents($dir.'/openvpn/server.log', "a log line\n");

        $run = $this->rotate($dir, '-d');

        $this->assertSame(0, $run['rc'], $run['output']);
        $this->assertStringNotContainsString('error:', $run['output'], 'the stanza parses without an error: '.$run['output']);
        $this->assertStringContainsString($dir.'/openvpn/server.log', $run['output'], 'the stanza reaches the OpenVPN server log');
    }

    public function testThirtyFiveDailyGenerationsSurviveAndTheLiveLogKeepsItsInodeAndMode(): void
    {
        $dir = $this->fixture();
        $log = $dir.'/openvpn/server.log';
        // OpenVPN creates the log 0600 (error.c: open(..., S_IRUSR | S_IWUSR)).
        file_put_contents($log, 'day-0');
        chmod($log, 0600);
        file_put_contents($log.'.1', 'day-1');
        chmod($log.'.1', 0600);
        for ($day = 2; $day <= 35; $day++) {
            file_put_contents($log.'.'.$day.'.gz', gzencode('day-'.$day));
        }
        $inode = fileinode($log);

        // One more day passes: logrotate is forced, as the daily timer does.
        $run = $this->rotate($dir, '-f');

        $this->assertSame(0, $run['rc'], $run['output']);
        $this->assertSame('day-0', $this->generation($log, 1), 'the live log rotates to generation 1');
        $this->assertSame('day-30', $this->generation($log, 31), 'the 30-day-old log survives the next rotation');
        $this->assertSame('day-34', $this->generation($log, 35), 'the history runs to 35 generations');
        $this->assertSame(null, $this->generation($log, 36), 'nothing older than 35 generations is kept');
        clearstatcache();
        $this->assertSame($inode, fileinode($log), 'the live file is truncated in place: the daemon keeps writing to the same descriptor');
        $this->assertSame(0, filesize($log), 'the live log starts empty');
        $this->assertSame(0600, fileperms($log) & 0777, 'the live log keeps its mode');
        $this->assertSame(0600, fileperms($log.'.1') & 0777, 'the rotated copy is no more readable than the live log');
        $this->assertSame(0600, fileperms($log.'.2.gz') & 0777, 'compressing a generation does not make it more readable');
    }

    public function testDaemonHoldingTheLogOpenForAppendWritesFromTheStartAfterRotation(): void
    {
        $dir = $this->fixture();
        $log = $dir.'/openvpn/server.log';
        file_put_contents($log, "before rotation\n");
        // OpenVPN's `log-append` opens the file O_APPEND and keeps the descriptor; mode 'a' is the same open.
        $daemon = fopen($log, 'a');
        $this->assertTrue(is_resource($daemon), 'the fixture daemon opens the log');

        $run = $this->rotate($dir, '-f');
        fwrite($daemon, "after rotation\n");
        fclose($daemon);

        $this->assertSame(0, $run['rc'], $run['output']);
        $this->assertSame("before rotation\n", $this->generation($log, 1), 'the old lines are kept as generation 1');
        $this->assertSame("after rotation\n", file_get_contents($log), 'the daemon lines land at the start of the truncated live log, with no gap');
    }

    public function testLogOverTheSizeCapRotatesWithoutWaitingForTheDay(): void
    {
        $dir = $this->fixture();
        $big = $dir.'/openvpn/server.log';
        $handle = fopen($big, 'c');
        ftruncate($handle, 101 * 1024 * 1024);
        fclose($handle);
        $small = $dir.'/openvpn/other.log';
        file_put_contents($small, str_repeat('x', 1024));

        // No -f: a log logrotate sees for the first time has not waited a day, so only the size rule can rotate it.
        $run = $this->rotate($dir, '');

        $this->assertSame(0, $run['rc'], $run['output']);
        clearstatcache();
        $this->assertSame(0, filesize($big), 'the oversize log is truncated');
        $this->assertSame(101 * 1024 * 1024, filesize($big.'.1'), 'its content is kept as generation 1');
        $this->assertSame(1024, filesize($small), 'a small log is left alone');
        $this->assertFalse(file_exists($small.'.1'), 'a small log is not rotated early');
    }

    public function testHostWithoutOpenvpnLogDirectoryRotatesCleanly(): void
    {
        $dir = $this->fixture(false);

        $run = $this->rotate($dir, '-f');

        $this->assertSame(0, $run['rc'], $run['output']);
        $this->assertStringNotContainsString('error:', $run['output'], 'a host that never ran OpenVPN gets no logrotate error: '.$run['output']);
        $this->assertFalse(file_exists($dir.'/openvpn'), 'logrotate does not create the log directory');
    }
}
