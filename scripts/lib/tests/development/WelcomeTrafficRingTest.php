<?php
/** Verify Welcome's own-account throttle ring reader, freshness and private-path source guard. */
namespace PMSS\Tests;

require_once __DIR__.'/WelcomeViewFixture.php';

class WelcomeTrafficRingTest extends TestCase
{
    use WelcomeViewFixture;

    public function testFreshAndBoundarySamplesKeepAllStateKeysAndUseTheRootCap(): void
    {
        $cases = [];
        foreach ([2000, 1999, 1100] as $at) $cases[] = ['samples' => [['t' => $at, 'thr' => 25, 'thr_mtime' => 1000]]];
        foreach ($this->read($cases) as [$state, $paths]) {
            $this->assertSame(['defaultCapMbit' => 100, 'effectiveCapMbit' => 25, 'isReduced' => true,
                'throttleFileExists' => true, 'throttleEnforced' => true, 'throttleFileMtime' => 1000], $state);
            $this->assertSame(['/var/lib/pmss/live/fixtur01.json'], $paths);
        }
    }

    public function testUnavailableMalformedStaleAndFutureSamplesNeverEnforceOrReviveOlderCaps(): void
    {
        $good = ['t' => 2000, 'thr' => 25, 'thr_mtime' => 1000];
        $cases = [null, '{', false, [], ['samples' => null], ['samples' => 'bad'], ['samples' => []]];
        $cases[] = ['samples' => ['unexpected' => $good]];
        foreach ([null, false, 'bad', [], ['t' => 2000], ['thr' => 25]] as $sample) $cases[] = ['samples' => [$sample]];
        foreach (['t' => [0, -1, 1099, 2001, '2000', 2000.5, true, [], null],
            'thr' => [0, -1, '25', 25.5, true, [], null],
            'thr_mtime' => [0, -1, 2001, '1000', true, [], null]] as $key => $values) {
            foreach ($values as $value) $cases[] = ['samples' => [$good, array_replace($good, [$key => $value])]];
        }
        // A newly unthrottled sample supersedes a still-fresh throttled one.
        $cases[] = ['samples' => [$good, ['t' => 2000, 'cpu' => 0, 'mem' => 0, 'tx' => 0, 'rx' => 0]]];
        foreach ($this->read($cases) as [$state]) {
            $this->assertSame(['defaultCapMbit' => 100, 'effectiveCapMbit' => 100, 'isReduced' => false,
                'throttleFileExists' => true, 'throttleEnforced' => false, 'throttleFileMtime' => null], $state);
        }
    }

    public function testCustomerPhpDoesNotReadSweptPrivateTreesExceptTheTrackedQuotaStamp(): void
    {
        $readers = [];
        foreach (glob($this->pmssRepoPath('etc/skel/www/*.php')) as $file) {
            preg_match_all('~/(?:var/run|run|var/log)/pmss[^\'"\s]*~', (string) file_get_contents($file), $matches);
            if ($matches[0] !== []) $readers[basename($file)] = $matches[0];
        }
        // Quota refresh is the sole known exception, tracked separately in #1126 (and #1122).
        $this->assertSame(['statsHelpers.php' => ['/var/run/pmss/quota-refresh']], $readers);
        $this->pmssAssertRepoFileNotContainsString('etc/skel/www/welcome.php', 'PMSS_TRAFFIC_LIMIT_STATE_DIR');
    }

    public function testInvalidAccountsAndSymlinkedRingsCannotSupplyThrottleFacts(): void
    {
        $ring = ['samples' => [['t' => 2000, 'thr' => 25, 'thr_mtime' => 1000]]];
        foreach ([false, [], ['name' => null], ['name' => []], ['name' => '../fixtur02'],
            ['name' => str_repeat('f', 65)], ['name' => "fixtur01\0"]] as $account) {
            [[$state, $paths]] = $this->read([$ring], $account);
            $this->assertSame(false, $state['throttleEnforced']);
            $this->assertSame([], $paths);
        }
        [[$state, $paths]] = $this->read([$ring], ['name' => 'fixtur01'], true);
        $this->assertSame(false, $state['throttleEnforced']);
        $this->assertSame([], $paths);
    }

    /** Filesystem observations are synthetic; the UID test separately exercises the real fixed path. */
    private function read(array $cases, $account = ['name' => 'fixtur01'], bool $link = false): array
    {
        return $this->pmssRunInlinePhpJson(<<<'PHP'
namespace WelcomeTrafficRingFixture;
function posix_geteuid() { return 61001; }
function posix_getpwuid($uid) { if ($uid !== 61001) throw new \RuntimeException('wrong UID'); return $GLOBALS['account']; }
function time() { return 2000; }
function is_link($path) { return $GLOBALS['link']; }
function is_file($path) { return $GLOBALS['payload'] !== null; }
function file_get_contents($path) { $GLOBALS['paths'][] = $path; return $GLOBALS['payload']; }
function pmssWelcomeTrafficDefaultCapMbitRead() { return 100; }
function pmssCustomerPositiveIntegerFileRead($path) { return 999; }
PHP
            .$this->welcomeTrafficFixtureSource().'[$cases, $account, $link] = '.var_export([$cases, $account, $link], true).';'.<<<'PHP'
$rows = [];
foreach ($cases as $case) {
    $GLOBALS['paths'] = [];
    $GLOBALS['payload'] = is_array($case) ? json_encode($case) : $case;
    $rows[] = [pmssWelcomeTrafficBandwidthStateBuild('/home/fixtur02/.throttle'), $GLOBALS['paths']];
}
echo json_encode($rows);
PHP);
    }
}
