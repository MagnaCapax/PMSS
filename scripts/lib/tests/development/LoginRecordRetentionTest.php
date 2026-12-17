<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/** Login records (auth.log, wtmp, btmp) are kept at least three months: ADR 0355, #1346. */
class LoginRecordRetentionTest extends TestCase
{
    private const RSYSLOG = 'etc/seedbox/config/template.logrotate.rsyslog';
    private const WTMP = 'etc/seedbox/config/template.logrotate.wtmp';
    private const BTMP = 'etc/seedbox/config/template.logrotate.btmp';

    /**
     * Split one logrotate template into stanzas; comments are dropped first.
     *
     * @return array<int, array{paths:array<int,string>, body:string}>
     */
    private function stanzas(string $relativePath): array
    {
        $source = (string) preg_replace('/^\s*#.*$/m', '', $this->pmssReadRepoFile($relativePath));
        $this->assertTrue((bool) preg_match_all('/^([^\s{][^{]*?)\s*\{(.*?)^\}/ms', $source, $found, PREG_SET_ORDER), $relativePath.' has no stanza');
        $stanzas = [];
        foreach ($found as $one) {
            $stanzas[] = ['paths' => preg_split('/\s+/', trim($one[1])), 'body' => $one[2]];
        }
        return $stanzas;
    }

    /** The one stanza whose path list contains $path. */
    private function stanzaFor(string $relativePath, string $path): array
    {
        $hits = array_values(array_filter($this->stanzas($relativePath), static function (array $stanza) use ($path): bool {
            return in_array($path, $stanza['paths'], true);
        }));
        $this->assertSame(1, count($hits), $path.' must be defined exactly once in '.$relativePath);
        return $hits[0];
    }

    /** Rotation count of a stanza body. */
    private function rotateCount(string $body): int
    {
        $this->assertTrue((bool) preg_match('/^\s*rotate\s+(\d+)\s*$/m', $body, $match), 'stanza has no rotate count');
        return (int) $match[1];
    }

    /** The longest run of three consecutive calendar months, in days, over a leap and a plain year. */
    private function longestThreeMonthsInDays(): int
    {
        $longest = 0;
        foreach ([2027, 2028] as $year) {
            for ($month = 1; $month <= 12; $month++) {
                $start = new \DateTimeImmutable(sprintf('%d-%02d-01', $year, $month));
                $longest = max($longest, (int) $start->diff($start->modify('+3 months'))->days);
            }
        }
        return $longest;
    }

    public function testAuthLogHasItsOwnStanzaCoveringThreeMonthsOfDailyGenerations(): void
    {
        $auth = $this->stanzaFor(self::RSYSLOG, '/var/log/auth.log');
        $this->assertSame(['/var/log/auth.log'], $auth['paths']);
        $this->assertStringContainsAllStrings(['daily', 'maxsize 500M', 'missingok', 'notifempty', 'compress', 'delaycompress', 'sharedscripts', '/usr/lib/rsyslog/rsyslog-rotate'], $auth['body'], 'auth.log stanza: ');
        $this->assertSame(92, $this->longestThreeMonthsInDays());
        $this->assertTrue($this->rotateCount($auth['body']) >= $this->longestThreeMonthsInDays(), 'daily auth.log generations must cover the longest three months');
    }

    public function testOtherOsLogsKeepTheirSevenDayStanza(): void
    {
        $shared = $this->stanzaFor(self::RSYSLOG, '/var/log/syslog');
        $this->assertSame(7, $this->rotateCount($shared['body']));
        $this->assertStringContainsAllStrings(['daily', 'maxsize 500M', 'sharedscripts'], $shared['body'], 'shared OS-log stanza: ');
    }

    public function testNoLogIsDefinedTwiceAcrossTheManagedTemplates(): void
    {
        $paths = [];
        foreach ([self::RSYSLOG, self::WTMP, self::BTMP] as $template) {
            foreach ($this->stanzas($template) as $stanza) {
                $paths = array_merge($paths, $stanza['paths']);
            }
        }
        $this->assertSame($paths, array_values(array_unique($paths)), 'logrotate rejects a log defined twice');
    }

    public function testWtmpAndBtmpKeepFourMonthlyGenerationsGzippedAfterTheNewest(): void
    {
        foreach ([[self::WTMP, '/var/log/wtmp'], [self::BTMP, '/var/log/btmp']] as [$template, $path]) {
            $stanza = $this->stanzaFor($template, $path);
            $this->assertSame([$path], $stanza['paths']);
            $this->assertTrue($this->rotateCount($stanza['body']) >= 4, $path.' needs three months plus a generation of slack');
            $this->assertStringContainsAllStrings(['monthly', 'missingok', 'compress', 'delaycompress'], $stanza['body'], $path.': ');
            $this->assertMatches('#\n\s+compress\n\s+delaycompress\n#', $stanza['body'], $path.' compress + delaycompress');
        }
    }

    public function testWtmpKeepsDebiansMinsizeAndBtmpKeepsCalendarMonthGenerations(): void
    {
        // minsize stays so a quiet host's multi-year wtmp is not cut down to months.
        $this->assertStringContainsString('minsize 1M', $this->stanzaFor(self::WTMP, '/var/log/wtmp')['body']);
    }

    public function testLoginRecordsAreNeverCreatedWorldAccessible(): void
    {
        // Debian's wtmp stanza creates 0664; PMSS removes other-read from wtmp (sessionHistoryPermissions.php).
        foreach ([[self::WTMP, '/var/log/wtmp', '0640'], [self::BTMP, '/var/log/btmp', '0660']] as [$template, $path, $mode]) {
            $body = $this->stanzaFor($template, $path)['body'];
            $this->assertTrue((bool) preg_match('/^\s*create\s+([0-7]{3,4})\s+root\s+utmp\s*$/m', $body, $match), $path.' needs an explicit create mode');
            $this->assertSame($mode, $match[1]);
            $this->assertSame(0, octdec($match[1]) & 0007, $path.' must carry no other-access bits');
            $this->assertSame(0, octdec($match[1]) & ~0660, $path.' must stay within owner and group access');
        }
        $this->assertStringNotContainsString('create', $this->stanzaFor(self::RSYSLOG, '/var/log/auth.log')['body'], 'auth.log keeps the mode rsyslog gave it');
    }

    /** The comment block directly above the stanza whose first path starts with $firstPath (ADR 0357: the reader must see why). */
    private function commentAbove(string $relativePath, string $firstPath): string
    {
        $lines = preg_split('/\R/', $this->pmssReadRepoFile($relativePath));
        $index = null;
        foreach ($lines as $number => $line) {
            if (strpos($line, $firstPath) === 0) {
                $index = $number;
                break;
            }
        }
        $this->assertTrue($index !== null, $firstPath.' is not in '.$relativePath);
        $comment = [];
        while ($index > 0 && strpos($lines[$index - 1], '#') === 0) {
            array_unshift($comment, $lines[--$index]);
        }
        return implode("\n", $comment);
    }

    public function testSecurityLogStanzasPointAtTheAdrThatExplainsTheLongRetention(): void
    {
        foreach ([[self::RSYSLOG, '/var/log/auth.log'], [self::WTMP, '/var/log/wtmp'], [self::BTMP, '/var/log/btmp'],
            ['etc/seedbox/config/template.logrotate.pmss', '/var/log/pmss/users.log']] as [$template, $firstPath]) {
            $comment = $this->commentAbove($template, $firstPath);
            $this->assertStringContainsAllStrings(['ADR 0357', 'Emergency cleanup'], $comment, $template.' comment above '.$firstPath.': ');
        }
    }

    public function testUpdateInstallsWtmpAndBtmpOverDebiansOwnFiles(): void
    {
        // Run the policy install with the system paths mapped into fixture directories: each target ends up equal to its
        // template, including the two Debian-owned files that already exist with other content.
        $root = $this->pmssMakeTempDir('pmss-logrotate-install-');
        $this->pmssWriteFiles($root, ['logrotate.d/wtmp' => "# Debian's own wtmp\n", 'logrotate.d/btmp' => "# Debian's own btmp\n", 'logrotate.d/rsyslog' => "# Debian's own rsyslog\n"]);
        $script = <<<'PHP'
namespace LogrotateInstallFixture;
function map($path) { return strtr($path, ['/etc/seedbox/config/' => $GLOBALS['templates'].'/', '/etc/logrotate.d/' => $GLOBALS['targets'].'/']); }
function is_file($path) { return \is_file(map($path)); }
function runStep($description, $command) { exec(map($command), $output, $rc); return $rc; }
function pmssLogStatus($status, $message) { $GLOBALS['skipped'][] = $message; }
PHP;
        $script .= '$GLOBALS["templates"] = '.var_export($this->pmssRepoPath('etc/seedbox/config'), true).'; $GLOBALS["targets"] = '.var_export($root.'/logrotate.d', true).'; $GLOBALS["skipped"] = [];'
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/update/services/logrotate.php', 'LogrotateInstallFixture')
            .'pmssLogrotatePoliciesInstall(); pmssLogrotatePoliciesInstall(); echo json_encode($GLOBALS["skipped"]);';
        $this->assertSame([], $this->pmssRunInlinePhpJson($script), 'No template is missing');
        foreach (['pmss' => 'pmss-update', 'rsyslog' => 'rsyslog', 'wtmp' => 'wtmp', 'btmp' => 'btmp'] as $template => $target) {
            $this->assertSame($this->pmssReadRepoFile('etc/seedbox/config/template.logrotate.'.$template), file_get_contents($root.'/logrotate.d/'.$target), $target);
            $this->assertSame(0644, fileperms($root.'/logrotate.d/'.$target) & 07777, $target);
        }
    }

    public function testLogrotateAcceptsTheTemplatesAndReadsTheRetentionCounts(): void
    {
        // Debian keeps logrotate in /usr/sbin, which an unprivileged test account's PATH may omit.
        $logrotate = is_executable('/usr/sbin/logrotate') ? '/usr/sbin/logrotate' : '';
        if ($logrotate === '' && $this->pmssExecShellCommand('command -v logrotate')['rc'] === 0) {
            $logrotate = 'logrotate';
        }
        if ($logrotate === '') {
            throw new SkipTest('requires logrotate');
        }
        $dir = $this->pmssMakeTempDir('pmss-login-retention-');
        $config = '';
        foreach ([self::RSYSLOG, self::WTMP, self::BTMP] as $template) {
            $config .= str_replace('/var/log/', $dir.'/', $this->pmssReadRepoFile($template))."\n";
        }
        foreach (['auth.log', 'wtmp', 'btmp'] as $name) {
            file_put_contents($dir.'/'.$name, str_repeat('x', 1100000));
        }
        // An absent state file prints an "error:" line even in debug mode.
        file_put_contents($dir.'/state', "logrotate state -- version 2\n");
        file_put_contents($dir.'/logrotate.conf', $config);
        chmod($dir.'/logrotate.conf', 0644);
        $run = $this->pmssExecShellCommand($logrotate.' -d -s '.escapeshellarg($dir.'/state').' '.escapeshellarg($dir.'/logrotate.conf'));
        $this->assertSame(0, $run['rc'], $run['output']);
        $this->assertStringNotContainsString('error:', $run['output'], $run['output']);
        $this->assertMatches('#rotating pattern: '.preg_quote($dir.'/auth.log', '#').'[^\n]*\(92 rotations\)#', $run['output'], $run['output']);
        $this->assertMatches('#rotating pattern: '.preg_quote($dir.'/wtmp', '#').'[^\n]*monthly[^\n]*\(4 rotations\)#', $run['output'], $run['output']);
        $this->assertMatches('#rotating pattern: '.preg_quote($dir.'/btmp', '#').'[^\n]*monthly[^\n]*\(4 rotations\)#', $run['output'], $run['output']);
    }
}
