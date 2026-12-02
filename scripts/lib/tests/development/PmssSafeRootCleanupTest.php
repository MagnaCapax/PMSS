<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
// Loading the tool only defines its functions — pmssRunCliEntrypointWithArgv's
// realpath(SCRIPT_FILENAME)===scriptPath guard means main() does NOT run on require.
require_once __DIR__.'/../../../util/safeRootCleanup.php';

/**
 * Proves the safety boundary of scripts/util/safeRootCleanup.php: the whitelist gate
 * REFUSES every customer/system/live path and ACCEPTS only regenerable cruft. This
 * tool deletes on production root filesystems, so the boundary is the load-bearing
 * safety property and must be verified before it ships.
 */
class PmssSafeRootCleanupTest extends TestCase
{
    /** The gate must REFUSE customer data, system config, and other never-touch trees. */
    public function testWhitelistRefusesCustomerAndSystemPaths(): void
    {
        $refused = [
            '/home/fixtur01/data/movie.mkv',
            '/home/fixtur02/.rtorrent.rc',
            '/var/www/site/index.php',
            '/var/www/html/10GiB.dat',       // a large SERVED file — needs human judgment, never auto-rm
            '/etc/passwd',
            '/etc/seedbox/config/version',
            '/root/.ssh/id_rsa',
            '/root/sysadmin.agentic.log',
            '/boot/vmlinuz-6.1.0',
            '/var/lib/mysql/ibdata1',
            '/var/spool/cron/crontabs/root',
            '/tmp/whatever',                 // not under any allow prefix
            '/var/cache/other/thing',        // /var/cache but not apt/archives
            '/srv/data',
            'relative/path',                 // not absolute
            '',
        ];
        foreach ($refused as $path) {
            $this->assertFalse(
                pmssSafeRootCleanupPathIsWhitelisted($path),
                "MUST refuse to delete: {$path}"
            );
        }
    }

    /** The gate must REFUSE LIVE (non-rotated) logs — only their rotated siblings go. */
    public function testWhitelistRefusesLiveLogs(): void
    {
        $liveLogs = [
            '/var/log/syslog',
            '/var/log/kern.log',
            '/var/log/messages',
            '/var/log/auth.log',
            '/var/log/daemon.log',
            '/var/log/mail.log',
            '/var/log/nginx/access.log',     // live app log (non-rotated)
            '/var/log/nginx/error.log',
            '/var/log/some-unrecognized-file',
            '/var/log/pmss/system-stats.log', // live observability log, never cruft
        ];
        foreach ($liveLogs as $path) {
            $this->assertFalse(
                pmssSafeRootCleanupPathIsWhitelisted($path),
                "MUST refuse to delete live/non-rotated log: {$path}"
            );
        }
    }

    /** The gate must ACCEPT only genuinely regenerable, rotated/cruft classes. */
    public function testWhitelistAcceptsRegenerableCruft(): void
    {
        $accepted = [
            '/var/log/syslog.1',
            '/var/log/syslog.2.gz',
            '/var/log/kern.log.1',
            '/var/log/kern.log.4.gz',
            '/var/log/nginx/access.log.3.gz',
            '/var/log/apt/history.log.1.gz',
            '/var/log/mail.log.2.gz',
            '/var/log/messages.old',
            '/var/cache/apt/archives/nginx_1.24_amd64.deb',
            '/var/lib/apt/lists/partial/deb.debian.org_dists',
            '/var/log/atop/atop_20260101',
        ];
        foreach ($accepted as $path) {
            $this->assertTrue(
                pmssSafeRootCleanupPathIsWhitelisted($path),
                "should accept regenerable cruft: {$path}"
            );
        }
    }

    /** The rotated-log predicate distinguishes rotations from live logs by name. */
    public function testRotatedLogPredicate(): void
    {
        foreach (['syslog.1', 'syslog.2.gz', 'foo.gz', 'bar.old', 'kern.log.10.gz'] as $name) {
            $this->assertTrue(
                pmssSafeRootCleanupIsRotatedLog('/var/log/'.$name),
                "should be rotated: {$name}"
            );
        }
        foreach (['syslog', 'kern.log', 'messages', 'access.log', 'auth.log'] as $name) {
            $this->assertFalse(
                pmssSafeRootCleanupIsRotatedLog('/var/log/'.$name),
                "must NOT be treated as rotated (live log): {$name}"
            );
        }
    }

    /** Security logs (ADR 0357) are classed by basename prefix, any generation, any directory. */
    public function testSecurityLogClassification(): void
    {
        foreach (['/var/log/auth.log', '/var/log/auth.log.1', '/var/log/auth.log.92.gz', '/var/log/auth.log-20261101.gz',
            '/var/log/wtmp', '/var/log/wtmp.1', '/var/log/wtmp.4.gz', '/var/log/btmp.1', '/var/log/btmp.3.gz',
            '/var/log/lastlog', '/var/log/lastlog.1', '/var/log/faillog', '/var/log/pmss/users.log.1',
            '/var/log/pmss/users.jsonl.2.gz', '/var/log/pmss/wtmp.1'] as $path) {
            $this->assertTrue(pmssSafeRootCleanupIsSecurityLog($path), "security log: {$path}");
        }
        foreach (['/var/log/syslog.1', '/var/log/kern.log.4.gz', '/var/log/daemon.log.2.gz', '/var/log/mail.log.1',
            '/var/log/authentication.log.1', '/var/log/nginx/auth.access.log.2.gz', '/var/log/fail2ban.log.1',
            '/var/log/pmss/users/alice.log.1', '/var/log/pmss/userDbCleanup.log.1.gz', '/var/log/atop/atop_20260101'] as $path) {
            $this->assertFalse(pmssSafeRootCleanupIsSecurityLog($path), "not a security log: {$path}");
        }
    }

    /** Last tier, not never: rotated security logs stay deletable by the per-file gate, live ones never. */
    public function testRotatedSecurityLogsStayWhitelistedForTheLastTierAndLiveOnesDoNot(): void
    {
        foreach (['/var/log/auth.log.1', '/var/log/auth.log.92.gz', '/var/log/wtmp.1', '/var/log/btmp.3.gz',
            '/var/log/pmss/users.jsonl.2.gz'] as $path) {
            $this->assertTrue(pmssSafeRootCleanupPathIsWhitelisted($path), "last tier may remove: {$path}");
        }
        foreach (['/var/log/auth.log', '/var/log/wtmp', '/var/log/btmp', '/var/log/lastlog', '/var/log/faillog'] as $path) {
            $this->assertFalse(pmssSafeRootCleanupPathIsWhitelisted($path), "live, never removed: {$path}");
        }
    }

    /** The last-tier floor is never below 90, so a low --min-pct cannot make it the first tier. */
    public function testSecurityLogFloorNeverDropsBelowNinety(): void
    {
        foreach ([[0, 90], [1, 90], [89, 90], [90, 90], [95, 95], [100, 100]] as [$minPct, $floor]) {
            $this->assertSame($floor, pmssSafeRootCleanupSecurityLogFloorPct($minPct), "--min-pct {$minPct}");
        }
    }

    /** The split keeps every candidate once, with its size, and only security logs leave the first tier. */
    public function testSplitSecurityLogsPartitionsCandidatesWithoutLosingAny(): void
    {
        $rotated = ['/var/log/syslog.1' => 20, '/var/log/auth.log.1' => 11, '/var/log/kern.log.2.gz' => 21, '/var/log/wtmp.1' => 14];
        [$other, $security] = pmssSafeRootCleanupSplitSecurityLogs($rotated);
        $this->assertSame(['/var/log/syslog.1' => 20, '/var/log/kern.log.2.gz' => 21], $other);
        $this->assertSame(['/var/log/auth.log.1' => 11, '/var/log/wtmp.1' => 14], $security);
        $this->assertSame([[], []], pmssSafeRootCleanupSplitSecurityLogs([]));
    }

    /** The ADR that explains the long retention names every prefix the tool treats as a security log. */
    public function testAdrNamesEverySecurityLogPrefix(): void
    {
        $adr = $this->pmssReadRepoFile('docs/adr/0357-security-logs-are-kept-longer-and-cleaned-last.md');
        foreach (pmssSafeRootCleanupSecurityLogPrefixes() as $prefix) {
            $this->assertStringContainsString('`'.$prefix.'`', $adr, "ADR 0357 must name the security log prefix {$prefix}");
        }
    }

    /** Root use percent: rounded like the tool reports it, and 0 when the capacity is unknown. */
    public function testRootUsePercent(): void
    {
        $this->assertSame(95, pmssSafeRootCleanupRootUsePct(500, 10000));
        $this->assertSame(0, pmssSafeRootCleanupRootUsePct(0, 0));
        $this->assertSame(100, pmssSafeRootCleanupRootUsePct(0, 10000));
        $this->assertSame(0, pmssSafeRootCleanupRootUsePct(10000, 10000));
    }

    /** deny-prefix wins over the rotated-log accept: a rotated NAME under a denied tree is refused. */
    public function testDenyPrefixBeatsRotatedAccept(): void
    {
        $this->assertFalse(
            pmssSafeRootCleanupPathIsWhitelisted('/var/www/logs/access.log.1.gz'),
            'a rotated-log-looking name under a denied tree (/var/www) must still be refused'
        );
        $this->assertFalse(
            pmssSafeRootCleanupPathIsWhitelisted('/home/user/backup.tar.1.gz'),
            'a rotated-looking name under /home must be refused'
        );
    }
}
