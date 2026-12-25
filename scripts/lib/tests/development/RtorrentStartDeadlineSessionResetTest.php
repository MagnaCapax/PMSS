<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once dirname(__DIR__, 2).'/rtorrent/sessionResetLoad.php';

/**
 * Whole watchdog episodes on a real home and real markers (ADR 0396, Refs #1223). Only the
 * launcher process and the host load verdict are stand-ins; the session move is the real one.
 */
final class RtorrentStartDeadlineSessionResetTest extends LibraryFixtureTestCase
{
    private const STARVED = 'host CPU starved (cpu steal 59.0% >= 25%)';

    protected function pmssTempDirFixtureArguments(): array { return ['tempDir', 'pmss-rtorrent-deadline-']; }

    /**
     * Run one cron pass per entry of $passes against an account whose session holds a torrent state file.
     *
     * @param string[] $starts   Outcome of each start the watchdog makes: crash, outerTimeout or innerTimeout.
     * @param int[]    $starved  First and last pass on which the host reads as CPU starved (none when empty).
     * @param int      $runtimeMode Mode of the runtime directory; one others can write leaves no backoff marker.
     * @return array{rows: array<int, array{intact: bool, quarantines: int}>, messages: string[]}
     */
    private function episode(array $starts, int $passes, array $starved = [], int $runtimeMode = 0700): array
    {
        $user = $this->pmssCurrentOwner();
        if ($user === '') throw new SkipTest('POSIX account lookup unavailable');
        $home = $this->tempDir.'/'.$user;
        $this->pmssWriteFile($home.'/session/resume.dat', 'session state');
        $runtime = $this->pmssEnsureDir($this->tempDir.'/runtime', $runtimeMode);
        @chmod($runtime, $runtimeMode);
        $stateDir = $this->pmssEnsureDir($this->tempDir.'/state', 0700);

        // Stand-ins sit in the namespace that also holds the inlined copies of the code under test; every
        // other helper (markers, counter, the session move) is the real one, loaded once from the repository.
        $standIns = <<<'PHP'
function pmssValidateUsername($user) { return true; }
function rtorrentProcessRestartMarkerPath($user) { return $GLOBALS['stateDir'].'/checkRtorrent-restart-'.$user.'.ts'; }
// The launcher boundary: a deadline inside startRtorrent opens the account's backoff window, then the launcher exits 1.
function pmssCommandPipedCapture(...$args) {
    $start = array_shift($GLOBALS['starts']);
    if ($start === 'innerTimeout') pmssUserWatchdogBackoffRecord($GLOBALS['user'], 'rtorrent');
    return ['rc' => $start === 'outerTimeout' ? 124 : 1, 'stdout' => '', 'stderr' => '', 'timed_out' => $start === 'outerTimeout'];
}
function pmssAccountPathRun(...$args) { return true; }
function pmssCheckRtorrentSessionResetHostStarvation(...$args) {
    $window = $GLOBALS['starved'];
    return $window !== [] && $GLOBALS['pass'] >= $window[0] && $GLOBALS['pass'] <= $window[1] ? $GLOBALS['reason'] : '';
}
function pmssCheckRtorrentLogBoth($user, $message, $debug) { $GLOBALS['messages'][] = $message; }
function pmssUserLog($user, $message) { $GLOBALS['messages'][] = 'account log: '.$message; }
function pmssCheckRtorrentStaggerAfterRecentReboot(...$args) { return false; }
function pmssCheckRtorrentCleanupStaleSocket(...$args) {}
function rtorrentScgiSocketPath($user) { return '/nonexistent/rtorrent.socket'; }
PHP;
        $script = $this->pmssLibraryFixture('RtorrentDeadlineEpisodeFixture', [
            'scripts/lib/rtorrent/watchdogMissing.php', 'scripts/lib/rtorrent/sessionResetPreflight.php',
            'scripts/lib/rtorrent/processLifecycle.php', 'scripts/lib/user/watchdogTimeout.php',
        ], $standIns.'require_once '.var_export($this->pmssRepoPath('scripts/lib/rtorrent/watchdog.php'), true).';')
            .'$GLOBALS["user"] = '.var_export($user, true).'; $GLOBALS["stateDir"] = '.var_export($stateDir, true)
            .'; $GLOBALS["starts"] = '.var_export($starts, true).'; $GLOBALS["starved"] = '.var_export($starved, true)
            .'; $GLOBALS["reason"] = '.var_export(self::STARVED, true)
            .'; $home = '.var_export($home, true).'; $passes = '.var_export($passes, true).';'
            .<<<'PHP'
$GLOBALS['messages'] = [];
$user = $GLOBALS['user'];
$state = rtorrentProcessWatchdogStatePaths($GLOBALS['stateDir'], $user);
$log = static function (string $message, bool $force) { $GLOBALS['messages'][] = $message; };
$rows = [];
for ($pass = 1; $pass <= $passes; $pass++) {
    $GLOBALS['pass'] = $pass;
    // The cron pass skips an account inside its 15-minute backoff window: the next pass that acts comes after it.
    if (pmssUserWatchdogBackoffActive($user, 'rtorrent')) @unlink((string) pmssUserWatchdogBackoffPath($user, 'rtorrent'));
    pmssCheckRtorrentHandleMissingProcess($user, $home, false, [], $state, $log, false, 180, 3, 99);
    $rows[] = ['intact' => is_file($home.'/session/resume.dat'), 'quarantines' => count(glob($home.'/session.broken-*'))];
}
echo json_encode(['rows' => $rows, 'messages' => $GLOBALS['messages']]);
PHP;
        return $this->pmssRunInlinePhpJson($script, ['PMSS_TEST_MODE' => '1', 'PMSS_RUNTIME_DIR' => $runtime]);
    }

    /** @param array<int, array{intact: bool}> $rows */
    private function intactPattern(array $rows): string
    {
        return implode('', array_map(static function (array $row): string { return $row['intact'] ? 'I' : 'x'; }, $rows));
    }

    public function testStartsEndedByTheirOutsideDeadlineNeverSetTheSessionAside(): void
    {
        $result = $this->episode(array_fill(0, 8, 'outerTimeout'), 8);
        $this->assertSame('IIIIIIII', $this->intactPattern($result['rows']));
        $this->assertSame(0, end($result['rows'])['quarantines']);
        $messages = implode("\n", $result['messages']);
        $this->assertStringContainsString('not counted toward the session reset: a deadline ended it', $messages);
        // The failure stays visible in the account log, with its count unmoved.
        $this->assertStringContainsString('rTorrent still missing after start attempt; persistent failure 0/99 (the start was not counted)', $messages);
    }

    public function testStartsWhoseInnerCommandHitItsDeadlineNeverSetTheSessionAside(): void
    {
        $result = $this->episode(array_fill(0, 8, 'innerTimeout'), 8);
        $this->assertSame('IIIIIIII', $this->intactPattern($result['rows']));
        $this->assertSame(0, end($result['rows'])['quarantines']);
    }

    public function testAnOutsideDeadlineIsStillUncountedWhenNoBackoffMarkerCanBeWritten(): void
    {
        // A runtime directory others can write is refused for the backoff marker: only the launcher's own deadline is left to see.
        $result = $this->episode(array_fill(0, 8, 'outerTimeout'), 8, [], 0777);
        $this->assertSame('IIIIIIII', $this->intactPattern($result['rows']));
    }

    public function testCrashedStartsStillSetTheSessionAsideAfterThreeFailures(): void
    {
        $result = $this->episode(array_fill(0, 6, 'crash'), 6);
        $this->assertSame('IIIxxx', $this->intactPattern($result['rows']));
        $this->assertSame([0, 0, 0, 1, 1, 1], array_column($result['rows'], 'quarantines'));
        $this->assertStringContainsString('persistent start failure recovery: reset session directory', implode("\n", $result['messages']));
    }

    public function testADeadlineStartNeitherCountsNorErasesEarlierCrashes(): void
    {
        // Crashes on starts 1, 2 and 4 are three failures; the deadline on start 3 adds nothing and removes nothing.
        $result = $this->episode(['crash', 'crash', 'outerTimeout', 'crash', 'crash', 'crash'], 6);
        $this->assertSame('IIIIxx', $this->intactPattern($result['rows']));
    }

    public function testStartsThatEndedWhileTheHostWasStarvedAreNotCounted(): void
    {
        // Six starved passes of starts that left no process: none counts, so three failures take the three passes after the host recovers.
        $result = $this->episode(array_fill(0, 9, 'crash'), 9, [1, 5]);
        $this->assertSame('IIIIIIIIx', $this->intactPattern($result['rows']));
        $this->assertStringContainsString('not counted toward the session reset: '.self::STARVED, implode("\n", $result['messages']));
    }

    public function testResetWaitsOutAStarvedHostThatArrivesAfterTheCountWasReached(): void
    {
        // Three counted failures on a healthy host, then the host starves at the pass that would reset.
        $result = $this->episode(array_fill(0, 7, 'crash'), 7, [4, 5]);
        $this->assertSame('IIIIIxx', $this->intactPattern($result['rows']));
        $deferred = array_filter($result['messages'], static function (string $message): bool {
            return $message === 'session reset deferred: '.self::STARVED;
        });
        $this->assertSame(2, count($deferred), 'one visible deferral line per pass that wanted the reset on the starved host');
        $this->assertSame(1, end($result['rows'])['quarantines']);
    }

    /** Write a fixture proc tree: the pressure file (null = a kernel without PSI) and the first /proc/stat sample. */
    private function procRoot(?float $psiSome, array $statBefore): string
    {
        $root = $this->pmssEnsureDir($this->tempDir.'/proc-'.bin2hex(random_bytes(4)));
        if ($psiSome !== null) {
            $this->pmssWriteFile($root.'/pressure/cpu', sprintf("some avg10=1.00 avg60=%.2f avg300=1.00 total=1\nfull avg10=0.00 avg60=0.00 avg300=0.00 total=0\n", $psiSome));
        }
        $this->pmssWriteFile($root.'/stat', $this->statText($statBefore));
        return $root;
    }

    private function statText(array $counters): string
    {
        return 'cpu  '.implode(' ', $counters)."\ncpu0 ".implode(' ', $counters)."\nintr 1\n";
    }

    /** A diskIostat snapshot file as the cron writes it: serialized, with the steal average and the time it was taken. */
    private function iostatSnapshot(?float $stealPct, int $age = 60): string
    {
        $path = $this->tempDir.'/iostat-'.bin2hex(random_bytes(4));
        if ($stealPct !== null) $this->pmssWriteFile($path, serialize(['cpuStealPct' => $stealPct, 'time' => time() - $age]));
        return $path;
    }

    /** Observe the real gate against a fixture proc tree whose stat file moves by $stealDelta steal in 1000 elapsed ticks. */
    private function starvation(?float $psiSome, int $stealDelta, ?array &$paused = null, ?string $iostat = null): string
    {
        $before = [100, 0, 100, 800, 0, 0, 0, 0, 0, 0];
        $root = $this->procRoot($psiSome, $before);
        $paused = [];
        // The elapsed ticks are 1000: the steal delta plus the rest shared over user, system and idle.
        $rest = (1000 - $stealDelta) / 3;
        $after = [100 + $rest, 0, 100 + $rest, 800 + $rest, 0, 0, 0, $stealDelta, 0, 0];
        $pause = function (int $microseconds) use ($root, $after, &$paused): void {
            $paused[] = $microseconds;
            $this->pmssWriteFile($root.'/stat', $this->statText(array_map('intval', $after)));
        };
        return \pmssCheckRtorrentSessionResetHostStarvation($root, $pause, $iostat ?? $this->iostatSnapshot(null));
    }

    public function testHighCpuPressureDefersWithoutAnyStealReading(): void
    {
        $reason = $this->starvation(78.0, 0, $paused);
        $this->assertSame('host CPU starved (cpu pressure some avg60 78.0% >= 40%)', $reason);
        $this->assertSame([], $paused);
    }

    public function testHighStealInASampleDefersEvenWhenGuestPressureIsLow(): void
    {
        $this->assertSame('host CPU starved (cpu steal 85.0% >= 25%)', $this->starvation(10.0, 850, $paused));
        $this->assertSame([1000000], $paused);
    }

    public function testBoundariesAreInclusive(): void
    {
        $this->assertStringContainsString('some avg60 40.0%', $this->starvation(40.0, 0));
        $this->assertSame('', $this->starvation(39.9, 0));
        $this->assertStringContainsString('steal 25.0%', $this->starvation(0.0, 250));
        $this->assertSame('', $this->starvation(0.0, 249));
    }

    public function testAFreshIostatAverageAnswersForStealWithoutSampling(): void
    {
        $this->assertSame('host CPU starved (cpu steal 40.0% >= 25%)', $this->starvation(5.0, 0, $paused, $this->iostatSnapshot(40.0)));
        $this->assertSame([], $paused);
        // A quiet average also settles it: the sample, which would read 85 percent, is never taken.
        $this->assertSame('', $this->starvation(5.0, 850, $paused, $this->iostatSnapshot(3.0)));
        $this->assertSame([], $paused);
    }

    public function testAnOldOrUnusableIostatAverageFallsBackToTheSample(): void
    {
        foreach ([$this->iostatSnapshot(3.0, 3600), $this->iostatSnapshot(3.0, -600), $this->iostatSnapshot(null)] as $snapshot) {
            $this->assertSame('host CPU starved (cpu steal 85.0% >= 25%)', $this->starvation(5.0, 850, $paused, $snapshot));
            $this->assertSame([1000000], $paused);
        }
        $broken = $this->tempDir.'/iostat-broken';
        $this->pmssWriteFile($broken, 'not a serialized array');
        $this->assertStringContainsString('cpu steal 85.0%', $this->starvation(5.0, 850, $paused, $broken));
    }

    public function testOneVerdictServesEveryAccountOfAPass(): void
    {
        $root = $this->procRoot(10.0, [100, 0, 100, 800, 0, 0, 0, 0, 0, 0]);
        $samples = 0;
        $pause = function (int $microseconds) use ($root, &$samples): void {
            $samples++;
            $this->pmssWriteFile($root.'/stat', $this->statText([150, 0, 150, 850, 0, 0, 0, 850, 0, 0]));
        };
        $none = $this->iostatSnapshot(null);
        $first = \pmssCheckRtorrentSessionResetHostStarvation($root, $pause, $none);
        $this->assertSame('host CPU starved (cpu steal 85.0% >= 25%)', $first);
        $this->assertSame($first, \pmssCheckRtorrentSessionResetHostStarvation($root, $pause, $none));
        $this->assertSame(1, $samples, 'the second account of the pass reuses the verdict');
    }

    public function testAKernelWithoutPressureFilesIsJudgedOnStealAlone(): void
    {
        $this->assertSame('host CPU starved (cpu steal 85.0% >= 25%)', $this->starvation(null, 850));
        $this->assertSame('', $this->starvation(null, 10));
    }

    public function testALoadThatCannotBeMeasuredDefersLikeAFailedStorageMeasurement(): void
    {
        $unmeasured = 'host CPU load could not be measured';
        $noop = static function (): void {};
        $none = $this->iostatSnapshot(null);
        // Nothing readable, a stat row without the steal column, and a stat that never moves (no elapsed time).
        $this->assertSame($unmeasured, \pmssCheckRtorrentSessionResetHostStarvation($this->pmssEnsureDir($this->tempDir.'/proc-empty'), $noop, $none));
        $this->assertSame($unmeasured, \pmssCheckRtorrentSessionResetHostStarvation($this->procRoot(5.0, [100, 0, 100, 800, 0, 0, 0]), $noop, $none));
        $this->assertSame($unmeasured, \pmssCheckRtorrentSessionResetHostStarvation($this->procRoot(5.0, [100, 0, 100, 800, 0, 0, 0, 400, 0, 0]), $noop, $none));
    }
}
