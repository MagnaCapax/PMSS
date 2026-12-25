<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/EntrypointFixtureTestCase.php';
require_once __DIR__.'/../../cgroup/readLimitStatus.php';
require_once __DIR__.'/../../cgroup/directApply.php';
require_once __DIR__.'/../../../../etc/skel/www/readLimitNotice.php';

/** Read-limit status for the panel and private slice modes (ADR 0232); temp files only. */
class ReadLimitStatusTest extends EntrypointFixtureTestCase
{
    public function testDeliveredRateIsWholeTensAndPlaceholdersAreNoLimit(): void
    {
        foreach ([[15, 10], [20, 20], [29, 20], [5, 5], [1230, 1230]] as [$cap, $rate]) {
            $this->assertSame($rate, \pmssReadLimitDelivered($cap), (string) $cap);
        }
        foreach ([null, 0, -1, 1000000, 2000000] as $cap) $this->assertSame(null, \pmssReadLimitDelivered($cap));
    }

    public function testPublishSkipsPlaceholdersAndCountsRefusedWrites(): void
    {
        // No such accounts exist, so the guarded writer refuses each real limit: two failures, placeholders skipped.
        $this->assertSame(2, \pmssReadLimitStatusPublish(['pmss-test-a' => 30, 'pmss-test-b' => 1000000, 'pmss-test-c' => null, 'pmss-test-d' => 45], ['pmss-test-a' => true], 1800000000));
        $this->assertSame(0, \pmssReadLimitStatusPublish(['pmss-test-b' => 1000000], [], 1800000000));
        $this->assertSame(['read_limit' => 30, 'held' => true, 'updated' => 1800000000],
            json_decode(\pmssReadLimitStatusJson(30, true, 1800000000), true));
    }

    public function testHeldBelongsToTheObservedDeliveredLimit(): void
    {
        // Simulate the reported 17.8/s at 20, a rounded tie, a decrease, and missing evidence.
        $rows = $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('ReadLimitFixture',
            'scripts/lib/cgroup/readLimitStatus.php', <<<'PHP'
function pmssRootStageFileWrite($path, $raw, $user, $mode) {
    $GLOBALS['status'][$user] = [json_decode($raw, true), $mode]; return true;
}
PHP
        ).<<<'PHP'
$caps = ['up' => 3200, 'tie' => 29, 'down' => 19, 'missing' => 20, 'reset' => 20, 'quiet' => 20, 'placeholder' => 20];
$observed = ['seconds' => 299, 'rates' => array_fill_keys(array_keys($caps), 17.8),
    'held' => array_fill_keys(array_keys($caps), true), 'caps' => array_fill_keys(array_keys($caps), 20)];
unset($observed['caps']['missing']);
$observed['caps']['placeholder'] = 1000000;
$observed['rates']['reset'] = null;
$observed['rates']['quiet'] = 0.0;
$observed['held']['quiet'] = false;
pmssReadLimitStatusPublish($caps, $observed, 1800000000);
echo json_encode($GLOBALS['status']);
PHP);
        foreach ($rows as $user => [$status, $mode]) {
            $this->assertSame(0640, $mode);
            $this->assertSame(in_array($user, ['tie', 'down'], true), $status['held'], $user);
        }
        $this->assertSame(['read_limit' => 3200, 'held' => false, 'updated' => 1800000000,
            'sample' => ['limit' => 20, 'rate' => 17.8, 'seconds' => 299, 'held' => true]], $rows['up'][0]);
        $this->assertSame(0, $rows['quiet'][0]['sample']['rate']);
        foreach (['missing', 'reset', 'placeholder'] as $user) $this->assertFalse(isset($rows[$user][0]['sample']));
        $root = $this->pmssMakeTempDir('read-limit-up-');
        $this->pmssWriteFile($root.'/status', json_encode($rows['up'][0]));
        $html = \pmssReadLimitHtmlBuild(\pmssReadLimitStatusRead($root.'/status', 1800000000));
        $this->assertStringContainsAndOmitsStrings(['3,200', 'previous limit of 20'], ['currently at this limit'], $html);
    }

    public function testMalformedSamplesDoNotHideTheCurrentCapOrInventHistory(): void
    {
        $root = $this->pmssMakeTempDir('read-limit-sample-');
        $sample = ['limit' => 20, 'rate' => 17.8, 'seconds' => 300, 'held' => true];
        foreach ([['limit' => 0], ['limit' => '20'], ['rate' => -1], ['rate' => '17.8'], ['held' => 1],
            ['rate' => PHP_FLOAT_MAX], ['seconds' => 59], ['seconds' => 901], ['seconds' => []]] as $bad) {
            $this->pmssWriteFile($root.'/status', \pmssReadLimitStatusJson(3200, false, 1700000000, null, $bad + $sample));
            $this->assertSame(['limit' => 3200, 'held' => false, 'updated' => 1700000000],
                \pmssReadLimitStatusRead($root.'/status', 1700000000));
        }
    }

    public function testPanelShowsOnlyAFreshWellFormedStatus(): void
    {
        $root = $this->pmssMakeTempDir('pmss-read-limit-', 0700); $now = 1800000000;
        $good = \pmssReadLimitStatusJson(40, false, $now - 300);
        $this->pmssWriteFiles($root, ['good' => $good, 'held' => \pmssReadLimitStatusJson(40, true, $now),
            'stale' => \pmssReadLimitStatusJson(40, false, $now - 901), 'future' => \pmssReadLimitStatusJson(40, false, $now + 61),
            'zero' => \pmssReadLimitStatusJson(0, false, $now), 'text' => '{"read_limit":"40","held":false,"updated":1800000000}',
            'bad' => 'not json', 'big' => str_repeat(' ', 5000).$good]);
        $this->assertSame(['limit' => 40, 'held' => false, 'updated' => $now - 300], \pmssReadLimitStatusRead($root.'/good', $now));
        $this->assertSame(['limit' => 40, 'held' => true, 'updated' => $now], \pmssReadLimitStatusRead($root.'/held', $now));
        foreach (['stale', 'future', 'zero', 'text', 'bad', 'big', 'missing'] as $name) {
            $this->assertSame(null, \pmssReadLimitStatusRead($root.'/'.$name, $now), $name);
            $this->assertSame('', \pmssReadLimitHtmlBuild(\pmssReadLimitStatusRead($root.'/'.$name, $now)), $name);
        }
        $this->pmssCreateSymlinkOrSkip($root.'/good', $root.'/link');
        $this->assertSame(null, \pmssReadLimitStatusRead($root.'/link', $now));
    }

    public function testPanelTextShowsTheLimitAndExplainsOnlyWhenHeld(): void
    {
        $this->assertSame('', \pmssReadLimitHtmlBuild(null));
        $quiet = \pmssReadLimitHtmlBuild(['limit' => 1240, 'held' => false]);
        $this->assertStringContainsAndOmitsStrings([
            '<strong>Disk read limit</strong>', 'pmss-storage-status-neutral',
            '<p>While the shared disk is busy, your account can make up to 1,240 small disk reads per second.</p>',
            '<p>This limit follows how busy the shared disk is and is recalculated every few minutes.</p>',
        ], ['currently at this limit', 'Downloads and file access can feel slower'], $quiet);
        $this->assertStringContainsAndOmitsStrings([
            '<strong>Disk read limit</strong>', 'pmss-storage-status-neutral', 'up to 20 small disk reads per second',
            'Read demand was high during the last interval.',
            'Downloads and file access can feel slower until the disk is less busy or your reading slows.',
        ], ['currently at this limit'], \pmssReadLimitHtmlBuild(['limit' => 20, 'held' => true]));
    }

    public function testBudgetStatusNamesTheMonthlyBudgetNotDiskContention(): void
    {
        $root = $this->pmssMakeTempDir('read-limit-budget-');
        $now = 1800000000;
        $this->pmssWriteFiles($root, ['budget' => \pmssReadLimitStatusJson(30, false, $now, 'monthly-budget'),
            'plain' => \pmssReadLimitStatusJson(30, false, $now)]);
        $this->assertSame(['limit' => 30, 'held' => false, 'updated' => $now, 'budget' => true], \pmssReadLimitStatusRead($root.'/budget', $now));
        $this->assertSame(['limit' => 30, 'held' => false, 'updated' => $now], \pmssReadLimitStatusRead($root.'/plain', $now));
        $this->assertStringContainsAndOmitsStrings([
            '<strong>Disk read limit</strong>', 'over its monthly disk I/O budget', 'up to 30 disk reads per second',
            'at least 3 days', 'Writes are not limited.',
        ], ['While the shared disk is busy', 'follows how busy the shared disk is'],
            \pmssReadLimitHtmlBuild(\pmssReadLimitStatusRead($root.'/budget', $now)));
    }

    public function testSlicePrivacyRefusesSystemIdsAndNeverTouchesNonRootDirectories(): void
    {
        $root = $this->pmssMakeTempDir('pmss-slice-privacy-', 0700);
        $this->pmssWriteFiles($root, ['blkio/user.slice/user-1001.slice/.keep' => '']);
        $slice = $root.'/blkio/user.slice/user-1001.slice';
        chmod($slice, 0755);
        // Under root the fixture directories would be root-owned; hand them to nobody so they stay out of scope.
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) { chown($slice, 65534); chown(dirname($slice), 65534); }
        $this->assertFalse(\pmssCgroupDirectSlicePrivacyApply(999, 1001, false, $root));
        $this->assertFalse(\pmssCgroupDirectSlicePrivacyApply(1001, 0, false, $root));
        // Test directories are not root-owned, so the helper must leave them exactly as they are.
        $this->assertTrue(\pmssCgroupDirectSlicePrivacyApply(1001, 1001, false, $root));
        $this->assertSame(0755, fileperms($slice) & 07777);
    }

    public function testSlicePrivacyCycleCoversTheUnifiedHierarchyAndSkipsUnknownAccounts(): void
    {
        $root = $this->pmssMakeTempDir('pmss-slice-privacy-v2-', 0700);
        $this->pmssWriteFiles($root, ['cg/user.slice/user-1001.slice/.keep' => '', 'users/fixtur01.json' => '{}',
            'users/fixtur02.json' => 'not json', 'users/Bad Name.json' => '{}']);
        $asked = [];
        \pmssCgroupDirectSlicePrivacyCycle($root.'/users', true, function (string $user) use (&$asked) {
            $asked[] = $user;
            return $user === 'fixtur01' ? ['uid' => 1001, 'gid' => 1001] : false;
        }, $root.'/cg');
        // A config that does not parse still names an account whose slice must be private.
        $this->assertSame(['fixtur01', 'fixtur02'], $asked);
    }

    /** Run the real cron cycle with its two collaborators replaced by recorders; the v1-only check ends the run. */
    public function testCronAppliesSlicePrivacyBeforeTheV1OnlyExit(): void
    {
        $cycle = $this->pmssEntrypointFileSource('scripts/lib/cgroup/directIopsCycle.php',
            ['declare(strict_types=1);' => ''], '/^require_once .*;$/m');
        $stubs = 'function pmssCgroupDirectSlicePrivacyCycle(string $dir, bool $dry): void { echo "slice-privacy\n"; }'
            .'function pmssCgroupDirectRequireRuntime(string $message): void { echo "v1-only-check\n"; exit(0); }';

        foreach ([false => ['slice-privacy', 'v1-only-check'], true => ['v1-only-check']] as $census => $expected) {
            $run = $this->pmssExecInlinePhp($stubs.$cycle.'pmssCgroupIopsCycle(false, '.var_export((bool) $census, true).');');
            $this->assertSame(0, $run['rc'], $run['output']);
            $this->assertSame($expected, $run['lines'], $census ? 'a census run must not change slice modes' : 'slice privacy must run before the v1-only exit');
        }
    }
}
