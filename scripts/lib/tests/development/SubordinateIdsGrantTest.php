<?php
/** Hermetic allocation and receiver tests: shadow commands only modify private fixture files. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once dirname(__DIR__, 2).'/user/subordinateIdsGrant.php';

class SubordinateIdsGrantTest extends LibraryFixtureTestCase
{
    public function setUp(): void
    {
        $this->pmssTrackEnvKeys(['PMSS_SUBUID_PATH', 'PMSS_SUBGID_PATH']);
    }

    public function testPathsPreservePerKindOverridesAndFallbacks(): void
    {
        foreach (['uid', 'gid'] as $kind) {
            $key = $kind === 'uid' ? 'PMSS_SUBUID_PATH' : 'PMSS_SUBGID_PATH';
            // The extracted path helper retains the original falsey-override fallback.
            foreach ([null, '', '0', '/fixture/sub'.$kind, '/fixture/with space/sub'.$kind] as $path) {
                putenv($path === null ? $key : $key.'='.$path);
                $this->assertSame($path ?: '/etc/sub'.$kind, \pmssSubordinateIdPath($kind));
            }
        }
    }

    public function testEmptyReservationsStartAtTheMinimumId(): void
    {
        $this->assertSame(100000, \pmssSubordinateIdFreeStart([], 65536));
    }

    public function testAdjacentReservationsAreSkipped(): void
    {
        $this->assertSame(100030, \pmssSubordinateIdFreeStart([[100000, 10], [100010, 20]], 10));
    }

    public function testUnsortedOverlappingReservationsAreSweptTogether(): void
    {
        $this->assertSame(100060, \pmssSubordinateIdFreeStart([
            [100040, 20], [100010, 20], [100000, 20], [100020, 30], [100005, 2],
        ], 10));
    }

    public function testAnExactSizeGapFits(): void
    {
        $this->assertSame(100010, \pmssSubordinateIdFreeStart([[100000, 10], [100030, 10]], 20));
    }

    public function testAGapOneIdTooShortIsSkipped(): void
    {
        $this->assertSame(100039, \pmssSubordinateIdFreeStart([[100000, 10], [100029, 10]], 20));
    }

    public function testNonPositiveAndOversizedRequestsHaveNoSpan(): void
    {
        foreach ([0, -1, 4294867296, PHP_INT_MAX] as $count) {
            $this->assertSame(null, \pmssSubordinateIdFreeStart([], $count));
        }
    }

    public function testTheExclusiveUpperBoundIsRespected(): void
    {
        // The last usable ID is 4294967294 because the exclusive end is bounded too.
        $this->assertSame(null, \pmssSubordinateIdFreeStart([[100000, 4294867295]], 1));
        $this->assertSame(4294967294, \pmssSubordinateIdFreeStart([[100000, 4294867294]], 1));
        $this->assertSame(100000, \pmssSubordinateIdFreeStart([], 4294867295));
    }

    public function testReservationsBelowTheMinimumCannotLowerTheStart(): void
    {
        $this->assertSame(100000, \pmssSubordinateIdFreeStart([[0, 1000], [99990, 10]], 10));
        $this->assertSame(100010, \pmssSubordinateIdFreeStart([[99990, 20]], 10));
    }

    public function testFreeSpansNeverOverlapAnyReservation(): void
    {
        // Check the interval invariant across sizes as well as the hand-calculated first-fit cases.
        $layouts = [[], [[0, 100001]], [[100010, 30], [100000, 20]],
            [[100000, 1], [100005, 1], [100010, 100]], [[100100, 50], [100050, 10], [100000, 40]]];
        foreach ($layouts as $reserved) {
            foreach ([1, 5, 10, 65536] as $count) {
                $first = \pmssSubordinateIdFreeStart($reserved, $count);
                $this->assertTrue(is_int($first) && $first >= 100000 && $first + $count <= 4294967295);
                $this->assertDisjoint($first, $count, $reserved);
            }
        }
    }

    public function testFreeStartEqualsTheSmallestDisjointStartOnRandomLayouts(): void
    {
        // A slow oracle that tries every start in turn must agree with the sweep for unsorted, nested and touching layouts.
        mt_srand(1502);
        for ($round = 0; $round < 400; $round++) {
            $reserved = [];
            for ($i = mt_rand(0, 9); $i > 0; $i--) {
                $reserved[] = [mt_rand(99900, 100600), mt_rand(1, 40)];
            }
            $count = mt_rand(1, 30);
            $expected = null;
            for ($start = 100000; $start <= 101000 && $expected === null; $start++) {
                $free = true;
                foreach ($reserved as [$from, $length]) {
                    if ($start < $from + $length && $from < $start + $count) $free = false;
                }
                if ($free) $expected = $start;
            }
            $this->assertSame($expected, \pmssSubordinateIdFreeStart($reserved, $count), json_encode([$reserved, $count]));
        }
    }

    public function testEntriesKeepEveryOwnerIncludingNumericOwnersAndLowIds(): void
    {
        // Reservations cannot reuse the account reader's low-ID or owner filters.
        $this->entryFile('uid', "1001:0:50\nfixtur02:99999:1\nfixtur01:100000:65536\n");
        $this->assertSame([['1001', 0, 50], ['fixtur02', 99999, 1], ['fixtur01', 100000, 65536]],
            \pmssSubordinateIdEntries('uid'));
    }

    public function testEntriesSkipBlankAndCommentLines(): void
    {
        $this->entryFile('uid', "\n# owner:start:count\n \t\nfixtur01:100000:1\n#end\n");
        $this->assertSame([['fixtur01', 100000, 1]], \pmssSubordinateIdEntries('uid'));
        $this->entryFile('uid', '');
        $this->assertSame([], \pmssSubordinateIdEntries('uid'));
    }

    public function testEntriesReadTheRequestedKindOnly(): void
    {
        $this->entryFile('uid', "fixtur01:100000:1\n");
        $this->entryFile('gid', "fixtur02:200000:2\n");
        $this->assertSame([['fixtur01', 100000, 1]], \pmssSubordinateIdEntries('uid'));
        $this->assertSame([['fixtur02', 200000, 2]], \pmssSubordinateIdEntries('gid'));
    }

    public function testEntriesRejectMissingFilesAndInvalidKinds(): void
    {
        putenv('PMSS_SUBUID_PATH='.$this->pmssMakeTempDir('pmss-subids-').'/missing');
        $this->assertSame(null, \pmssSubordinateIdEntries('uid'));
        foreach (['', 'UID', 'subuid', 'other'] as $kind) {
            $this->assertSame(null, \pmssSubordinateIdEntries($kind));
        }
    }

    public function testEntriesRejectAnyMalformedReservation(): void
    {
        $bad = ['owner:100000', 'owner:100000:1:extra', ':100000:1', 'owner:-100000:1',
            'owner:100000:-1', 'owner:1.5:1', 'owner:100000:1.5', 'owner:0x100000:1', 'owner:100000:0x10',
            'owner:100000:1 ', 'owner:100000 :1', "owner:100000:1\0", "owner:100000\0:1", "\0",
            'owner:100000:0', 'owner:999999999999999999999999:1', 'owner:100000:999999999999999999999999'];
        foreach ($bad as $line) {
            // A valid first record must never hide an unsafe reservation belonging to somebody else.
            $this->entryFile('uid', "fixtur01:100000:65536\n".$line."\n");
            $this->assertSame(null, \pmssSubordinateIdEntries('uid'), bin2hex($line));
        }
    }

    public function testEntriesRequireRepresentableEndsWithoutDiscardingHighIds(): void
    {
        // A high reservation still occupies IDs even though new grants have a lower upper bound.
        foreach (['owner:'.PHP_INT_MAX.':1', 'owner:'.(PHP_INT_MAX - 1).':2'] as $line) {
            $this->entryFile('uid', $line."\n");
            $this->assertSame(null, \pmssSubordinateIdEntries('uid'));
        }
        $this->entryFile('uid', 'owner:'.(PHP_INT_MAX - 1).":1\nowner:000100000:0002\n");
        $this->assertSame([['owner', PHP_INT_MAX - 1, 1], ['owner', 100000, 2]], \pmssSubordinateIdEntries('uid'));
    }

    public function testFreshTargetGetsTheFirstFree65536IdsForTheSecondSourceRange(): void
    {
        // The exact-size gap ends where the next owner's allocation begins.
        $before = "fixtur00:0:100000\nfixtur01:100000:65536\nfixtur02:231072:65536\n";
        $result = $this->grant($before, 131072);
        $this->assertSame(null, $result['error']);
        $this->assertSame(65536, $result['value']);
        $this->assertSame([[100000, 65536], [165536, 65536]], $result['uidRanges']);
        $this->assertSame($before."fixtur01:165536:65536\n", $result['uidFile']);
        $this->assertSame([['Granting subordinate uids 165536-231071 to fixtur01',
            "usermod '--add-subuids' '165536-231071' 'fixtur01'"]], $result['calls']);
        $this->assertDisjoint(165536, 65536, [[0, 100000], [100000, 65536], [231072, 65536], [1001, 1]]);
        $this->assertStringContainsAllStrings(['[INFO]', '65536', '131072', '165536-231071'], $result['logs'][0]);
    }

    public function testGrantUsesALargeEnoughGapBetweenOtherAccounts(): void
    {
        $result = $this->grant("fixtur01:100000:10\nother:100010:5\nother2:100050:100\n", 30);
        $this->assertSame(null, $result['error']);
        $this->assertSame(20, $result['value']);
        $this->assertSame([[100000, 10], [100015, 20]], $result['uidRanges']);
        $this->assertSame("usermod '--add-subuids' '100015-100034' 'fixtur01'", $result['calls'][0][1]);
    }

    public function testGrantSkipsAGapThatIsTooSmall(): void
    {
        $result = $this->grant("fixtur01:100000:10\nother:100010:5\nother2:100030:20\n", 30);
        $this->assertSame(null, $result['error']);
        $this->assertSame([[100000, 10], [100050, 20]], $result['uidRanges']);
        $this->assertSame("usermod '--add-subuids' '100050-100069' 'fixtur01'", $result['calls'][0][1]);
    }

    public function testNumericOwnerReservationsCountAsTheAccountsOwnIds(): void
    {
        // The existing numeric-owner block is held capacity, not a foreign collision.
        $result = $this->grant("1001:100000:65536\n", 131072);
        $this->assertSame(null, $result['error']);
        $this->assertSame(65536, $result['value']);
        $this->assertSame([[100000, 65536], [165536, 65536]], $result['uidRanges']);
        $this->assertSame(1, count($result['calls']));
    }

    public function testGroupGrantUsesSubgidsAndLeavesTheUidFileAlone(): void
    {
        $result = $this->grant("fixtur01:100000:65536\n", 131072, 'gid');
        $this->assertSame(null, $result['error']);
        $this->assertSame(65536, $result['value']);
        $this->assertSame('', $result['uidFile']);
        $this->assertSame([[100000, 65536], [165536, 65536]], $result['gidRanges']);
        $this->assertSame([['Granting subordinate gids 165536-231071 to fixtur01',
            "usermod '--add-subgids' '165536-231071' 'fixtur01'"]], $result['calls']);
    }

    public function testUnneededOrAlreadySatisfiedGrantsMakeNoCall(): void
    {
        // No required growth means no strict file scan, even with missing or malformed input.
        foreach ([[null, 0], [null, -1], ["fixtur01:100000:65536\n", 65536],
            ["1001:100000:65536\n", 1], ["fixtur01:100000:65536\nbad\n", 65536]] as [$file, $needed]) {
            $result = $this->grant($file, $needed);
            $this->assertSame(null, $result['error']);
            $this->assertSame(0, $result['value']);
            $this->assertSame([], $result['calls']);
            $this->assertSame($file, $result['uidFile']);
        }
    }

    public function testRepeatingTheGrantAddsNothing(): void
    {
        $result = $this->runFixture("fixtur01:100000:65536\n", '', <<<'PHP'
return [pmssSubordinateIdsEnsureTotal('fixtur01', 1001, 'uid', 131072),
    pmssSubordinateIdsEnsureTotal('fixtur01', 1001, 'uid', 131072)];
PHP
        );
        $this->assertSame(null, $result['error']);
        $this->assertSame([65536, 0], $result['value']);
        $this->assertSame(1, count($result['calls']));
        $this->assertSame([[100000, 65536], [165536, 65536]], $result['uidRanges']);
    }

    public function testExhaustedIdSpaceThrowsBeforeRunningAnyCommand(): void
    {
        $before = "other:100000:4294867295\n";
        $result = $this->grant($before, 1);
        $this->assertSame(['No free subordinate ID span for the target account', 1], $result['error']);
        $this->assertSame([], $result['calls']);
        $this->assertSame($before, $result['uidFile']);
    }

    public function testUnreadableMalformedOrInvalidKindGrantsFailClosed(): void
    {
        foreach ([null, "bad\n", "other:100000:0\n", "other:100000:1 \n"] as $file) {
            $result = $this->grant($file, 1);
            $this->assertSame(['Subordinate ID file is unreadable or malformed', 1], $result['error']);
            $this->assertSame([], $result['calls']);
            $this->assertSame($file, $result['uidFile']);
        }
        $result = $this->grant('', 1, 'invalid');
        $this->assertSame(['Subordinate ID file is unreadable or malformed', 1], $result['error']);
        $this->assertSame([], $result['calls']);
    }

    public function testUsermodFailureThrowsAndPreservesTheFile(): void
    {
        $before = "fixtur01:100000:65536\n";
        $result = $this->grant($before, 131072, 'uid', 'fail');
        $this->assertSame(['Granting target subordinate IDs failed', 1], $result['error']);
        $this->assertSame(1, count($result['calls']));
        $this->assertSame($before, $result['uidFile']);
    }

    public function testConcurrentOverlapRevokesOnlyTheNewGrant(): void
    {
        // Rollback must preserve the older target block and the concurrent owner's record.
        foreach (['uid', 'gid'] as $kind) {
            $before = "fixtur01:100000:65536\n";
            $result = $this->grant($before, 131072, $kind, 'race');
            $this->assertSame(['Granted subordinate ID span overlaps another account', 1], $result['error']);
            $this->assertSame([
                ['Granting subordinate '.$kind.'s 165536-231071 to fixtur01',
                    "usermod '--add-sub".$kind."s' '165536-231071' 'fixtur01'"],
                ['Revoking subordinate '.$kind.'s 165536-231071 from fixtur01',
                    "usermod '--del-sub".$kind."s' '165536-231071' 'fixtur01'"],
            ], $result['calls']);
            $this->assertSame($before."fixtur99:165536:1\n", $result[$kind.'File']);
            $this->assertSame([[100000, 65536]], $result[$kind.'Ranges']);
            $this->assertStringContainsAllStrings(['[ERR]', 'was revoked'], $result['logs'][1]);
        }
    }

    public function testAFailedRevokeIsReportedBecauseTheOverlapStaysInTheFile(): void
    {
        // The span stays with the concurrent owner's record, so the refusal and the log must say it is still there.
        $before = "fixtur01:100000:65536\n";
        $result = $this->grant($before, 131072, 'uid', 'racefail');
        $this->assertSame(['Granted subordinate ID span overlaps another account; revocation failed', 1], $result['error']);
        $this->assertSame(2, count($result['calls']));
        $this->assertSame($before."fixtur01:165536:65536\nfixtur99:165536:1\n", $result['uidFile']);
        $this->assertStringContainsAllStrings(['[ERR]', 'could NOT be revoked', "usermod --del-subuids 165536-231071 fixtur01"],
            $result['logs'][1]);
    }

    public function testSuccessfulExitWithoutAFileChangeCannotVerifyTheGrant(): void
    {
        // An unchanged allocation must fail verification despite the simulated zero exit code.
        $before = "fixtur01:100000:65536\n";
        $result = $this->grant($before, 131072, 'uid', 'noop');
        $this->assertSame(['Granted subordinate IDs could not be verified', 1], $result['error']);
        $this->assertSame(2, count($result['calls']));
        $this->assertSame("usermod '--del-subuids' '165536-231071' 'fixtur01'", $result['calls'][1][1]);
        $this->assertSame($before, $result['uidFile']);
        $this->assertStringContainsString('[ERR]', $result['logs'][1]);
    }

    public function testAnAccountsPrimaryIdIsNeverInsideTheGrantedSpan(): void
    {
        // Neither the lower boundary nor a primary inside a too-small gap may be delegated.
        foreach ([100000, 100005] as $primaryId) {
            $result = $this->grant('', 10, 'uid', 'normal', $primaryId);
            $this->assertSame(null, $result['error']);
            $this->assertSame([[$primaryId + 1, 10]], $result['uidRanges']);
            $this->assertDisjoint($result['uidRanges'][0][0], 10, [[$primaryId, 1]]);
        }
    }

    public function testReceiverMapsBothSourceRangesAfterGrantingBothKinds(): void
    {
        $file = "fixtur00:0:100000\nfixtur01:100000:65536\nfixtur02:165536:65536\n";
        $result = $this->runFixture($file, $file, <<<'PHP'
$source = ['uid' => 2200, 'gid' => 2300, 'subuid' => [[100000, 65536], [558752, 65536]],
    'subgid' => [[100000, 65536], [558752, 65536]]];
$first = pmssUserTransferReceiverConfig('fixtur01', '/home/fixtur01', $source);
$count = count($GLOBALS['calls']);
$second = pmssUserTransferReceiverConfig('fixtur01', '/home/fixtur01', $source);
return [$first, $second, $count, count($GLOBALS['calls'])];
PHP
        );
        // The second source block pairs with the first free target block after the neighbour's allocation.
        $expected = ['uid' => 1001, 'gid' => 1001, 'home' => '/home/fixtur01',
            'uidMap' => "0 1001 1\n100000 100000 65536\n558752 231072 65536\n",
            'gidMap' => "0 1001 1\n100000 100000 65536\n558752 231072 65536\n",
            'sourceUid' => 2200, 'sourceGid' => 2300];
        $this->assertSame(null, $result['error']);
        $this->assertSame([$expected, $expected, 2, 2], $result['value']);
        $this->assertSame([
            ['Granting subordinate uids 231072-296607 to fixtur01', "usermod '--add-subuids' '231072-296607' 'fixtur01'"],
            ['Granting subordinate gids 231072-296607 to fixtur01', "usermod '--add-subgids' '231072-296607' 'fixtur01'"],
        ], $result['calls']);
    }

    public function testReceiverWithNoSourceSubordinatesMapsOnlyPrimaryIds(): void
    {
        // Missing allocation files are immaterial when only the primary mapping is needed.
        $result = $this->runFixture(null, null, <<<'PHP'
return pmssUserTransferReceiverConfig('fixtur01', '/home/fixtur01',
    ['uid' => 2200, 'gid' => 2300, 'subuid' => [], 'subgid' => []]);
PHP
        );
        $this->assertSame(null, $result['error']);
        $this->assertSame(['uid' => 1001, 'gid' => 1001, 'home' => '/home/fixtur01',
            'uidMap' => "0 1001 1\n", 'gidMap' => "0 1001 1\n", 'sourceUid' => 2200, 'sourceGid' => 2300], $result['value']);
        $this->assertSame([], $result['calls']);
    }

    public function testReceiverReusesAnAlreadySufficientAllocation(): void
    {
        $file = "fixtur01:100000:65536\n";
        $result = $this->runFixture($file, $file, <<<'PHP'
return pmssUserTransferReceiverConfig('fixtur01', '/home/fixtur01',
    ['uid' => 2200, 'gid' => 2300, 'subuid' => [[558752, 65536]], 'subgid' => [[558752, 65536]]]);
PHP
        );
        $this->assertSame(null, $result['error']);
        $this->assertSame("0 1001 1\n558752 100000 65536\n", $result['value']['uidMap']);
        $this->assertSame("0 1001 1\n558752 100000 65536\n", $result['value']['gidMap']);
        $this->assertSame([], $result['calls']);
        $this->assertSame($file, $result['uidFile']);
        $this->assertSame($file, $result['gidFile']);
    }

    public function testReceiverCannotReturnAMapAfterAnOverlappingGrant(): void
    {
        // Verification must stop receiver setup before it can expose a usable map.
        $file = "fixtur01:100000:65536\n";
        $result = $this->runFixture($file, $file, <<<'PHP'
return pmssUserTransferReceiverConfig('fixtur01', '/home/fixtur01',
    ['uid' => 2200, 'gid' => 2300, 'subuid' => [[100000, 65536], [558752, 65536]], 'subgid' => []]);
PHP
        , 'race');
        $this->assertSame(['Granted subordinate ID span overlaps another account', 1], $result['error']);
        $this->assertSame(null, $result['value']);
        $this->assertSame(2, count($result['calls']));
        $this->assertSame("usermod '--del-subuids' '165536-231071' 'fixtur01'", $result['calls'][1][1]);
        $this->assertSame($file."fixtur99:165536:1\n", $result['uidFile']);
        $this->assertSame($file, $result['gidFile']);
    }

    public function testReceiverRefusesWhenEveryAdditionalIdBelongsToAnotherAccount(): void
    {
        $file = "fixtur01:100000:65536\nother:165536:4294801759\n";
        $result = $this->runFixture($file, $file, <<<'PHP'
return pmssUserTransferReceiverConfig('fixtur01', '/home/fixtur01',
    ['uid' => 2200, 'gid' => 2300, 'subuid' => [[100000, 65536], [558752, 65536]], 'subgid' => []]);
PHP
        );
        $this->assertSame(['No free subordinate ID span for the target account', 1], $result['error']);
        $this->assertSame(null, $result['value']);
        $this->assertSame([], $result['calls']);
        $this->assertSame($file, $result['uidFile']);
        $this->assertSame($file, $result['gidFile']);
    }

    /** Install a direct-reader fixture while retaining automatic environment and file cleanup. */
    private function entryFile(string $kind, string $contents): void
    {
        $path = $this->pmssMakeTempFile('pmss-subids-');
        file_put_contents($path, $contents);
        putenv(($kind === 'uid' ? 'PMSS_SUBUID_PATH' : 'PMSS_SUBGID_PATH').'='.$path);
    }

    /** Check the half-open interval invariant independently of the allocation helper. */
    private function assertDisjoint(int $first, int $count, array $reserved): void
    {
        foreach ($reserved as [$start, $length]) {
            $this->assertTrue($first + $count <= $start || $start + $length <= $first);
        }
    }

    /** Exercise one grant with the other kind's file empty and all account commands intercepted. */
    private function grant(?string $contents, int $needed, string $kind = 'uid', string $mode = 'normal', int $primaryId = 1001): array
    {
        return $this->runFixture($kind === 'gid' ? '' : $contents, $kind === 'gid' ? $contents : '',
            "return pmssSubordinateIdsEnsureTotal('fixtur01', ".$primaryId.', '.var_export($kind, true).', '.$needed.');', $mode);
    }

    /** Load real grant/receiver functions in isolation; a strict shadow stub owns only temporary files. */
    private function runFixture(?string $uids, ?string $gids, string $action, string $mode = 'normal'): array
    {
        // Both paths are always overridden, including cases where one file is intentionally absent.
        $root = $this->pmssMakeTempDir('pmss-subids-grant-');
        $env = ['PMSS_SUBUID_PATH' => $root.'/subuid', 'PMSS_SUBGID_PATH' => $root.'/subgid'];
        foreach (['PMSS_SUBUID_PATH' => $uids, 'PMSS_SUBGID_PATH' => $gids] as $key => $contents) {
            if ($contents !== null) file_put_contents($env[$key], $contents);
        }
        // Keep the command builder real; only execution, logging and account lookup are intercepted.
        $script = $this->pmssLibraryFixture('SubordinateGrantFixture', [
            'scripts/lib/user/subordinateIdsGrant.php', 'scripts/lib/userTransfer/receiverNamespace.php',
        ], <<<'PHP'
class RuntimeException extends \RuntimeException {}
$GLOBALS['calls'] = [];
$GLOBALS['unexpected'] = [];
$GLOBALS['logs'] = [];
function logMessage($message) { $GLOBALS['logs'][] = $message; }
function pmssUserAccountLookup($user) { return ['uid' => 1001, 'gid' => 1001]; }
function runStep($label, $command)
{
    $GLOBALS['calls'][] = [$label, $command];
    // Match the real pmssBuildCommand quoting; never interpret or execute shell input.
    if (!preg_match("~^usermod '(--(?:add|del)-sub(?:uids|gids))' '([0-9]+)-([0-9]+)' '([a-z][a-z0-9]*)'$~D", $command, $match)
        || (int) $match[3] < (int) $match[2]) {
        $GLOBALS['unexpected'][] = $command;
        return 2;
    }
    if ($GLOBALS['mode'] === 'fail') return 1;
    if ($GLOBALS['mode'] === 'racefail' && strpos($match[1], '--del-') === 0) return 1;
    if ($GLOBALS['mode'] === 'noop') return 0;
    $kind = strpos($match[1], 'uids') !== false ? 'uid' : 'gid';
    $path = pmssSubordinateIdPath($kind);
    $contents = file_get_contents($path);
    $line = $match[4].':'.$match[2].':'.((int) $match[3] - (int) $match[2] + 1);
    if (strpos($match[1], '--add-') === 0) {
        if ($contents !== '' && substr($contents, -1) !== "\n") $contents .= "\n";
        $contents .= $line."\n";
        // Shadow can add the requested span even after a concurrent allocator claims it.
        if (in_array($GLOBALS['mode'], ['race', 'racefail'], true)) $contents .= 'fixtur99:'.$match[2].":1\n";
    } else {
        $contents = implode("\n", array_filter(explode("\n", $contents), static function ($entry) use ($line) {
            return $entry !== $line;
        }));
    }
    file_put_contents($path, $contents);
    return 0;
}
PHP
        );
        $script .= '$GLOBALS["mode"] = '.var_export($mode, true).'; $value = null; $error = null;'
            .'try { $value = (function () { '.$action.' })(); }'
            .'catch (\Throwable $e) { $error = [$e->getMessage(), $e->getCode()]; }'
            .<<<'PHP'
echo json_encode(['value' => $value, 'error' => $error, 'calls' => $GLOBALS['calls'],
    'unexpected' => $GLOBALS['unexpected'], 'logs' => $GLOBALS['logs'],
    'uidFile' => is_file(pmssSubordinateIdPath('uid')) ? file_get_contents(pmssSubordinateIdPath('uid')) : null,
    'gidFile' => is_file(pmssSubordinateIdPath('gid')) ? file_get_contents(pmssSubordinateIdPath('gid')) : null,
    'uidRanges' => pmssSubordinateIdRanges('fixtur01', 1001, 'uid'),
    'gidRanges' => pmssSubordinateIdRanges('fixtur01', 1001, 'gid')]);
PHP;
        $result = $this->pmssRunInlinePhpJson($script, $env);
        $this->assertSame([], $result['unexpected'], 'every command must match the shadow fixture contract');
        return $result;
    }
}
