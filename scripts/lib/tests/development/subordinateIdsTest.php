<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/user/subordinateIds.php';

/** Hermetic tests for subordinate owner ID selection. */
class SubordinateIdsTest extends TestCase
{
    public function setUp(): void
    {
        $this->pmssTrackEnvKeys(['PMSS_SUBUID_PATH', 'PMSS_SUBGID_PATH']);
    }

    private function fixture(string $kind, string $contents): void
    {
        $path = $this->pmssMakeTempFile('pmss-subordinate-');
        file_put_contents($path, $contents);
        putenv(($kind === 'uid' ? 'PMSS_SUBUID_PATH' : 'PMSS_SUBGID_PATH').'='.$path);
    }

    public function testMatchesUsernameAndNumericPrimaryId(): void
    {
        $this->fixture('uid', "fixtur01:100000:65536\n1001:200000:4096\nfixtur02:300000:1024\n");
        $this->assertSame([[100000, 65536], [200000, 4096]], \pmssSubordinateIdRanges('fixtur01', 1001, 'uid'));
    }

    public function testMultipleRangesAndSeparateGroupFile(): void
    {
        $this->fixture('gid', "fixtur01:100000:100\nfixtur01:200000:200\n");
        $this->fixture('uid', "fixtur01:300000:300\n");
        $this->assertSame([[100000, 100], [200000, 200]], \pmssSubordinateIdRanges('fixtur01', 1001, 'gid'));
        $this->assertSame([[300000, 300]], \pmssSubordinateIdRanges('fixtur01', 1001, 'uid'));
    }

    public function testRejectsInvalidRanges(): void
    {
        $this->fixture('uid', "fixtur01:99999:1\nfixtur01:100000:0\nfixtur01:abc:10\nfixtur01:100000:2x\nfixtur01:999999999999999999999999:1\nfixtur01:100000:999999999999999999999999\nfixtur01:100000:1\n"
            ."fixtur01:100000:-1\nfixtur01:100000:1.5\nfixtur01:100000:1\0\nfixtur01:100000: 1\n"
            .'fixtur01:'.PHP_INT_MAX.":1\nfixtur01:".(PHP_INT_MAX - 1).":2\nfixtur01:".(PHP_INT_MAX - 1).":1\n");
        $this->assertSame([[100000, 1], [PHP_INT_MAX - 1, 1]], \pmssSubordinateIdRanges('fixtur01', 1001, 'uid'));
    }

    public function testMissingFileReturnsNoRanges(): void
    {
        putenv('PMSS_SUBUID_PATH='.sys_get_temp_dir().'/pmss-subordinate-missing-'.bin2hex(random_bytes(6)));
        $this->assertSame([], \pmssSubordinateIdRanges('fixtur01', 1001, 'uid'));
    }

    public function testEmptyRangePredicateKeepsLegacyTest(): void
    {
        $this->assertSame('-uid 1001', \pmssOwnerIdSetFindPredicate('-uid', 1001, []));
        $this->assertSame('-gid 1002', \pmssOwnerIdSetFindPredicate('-gid', 1002, []));
    }

    public function testOneRangePredicate(): void
    {
        $this->assertSame('\\( -uid 1001 -o \\( -uid +99999 -uid -165536 \\) \\)',
            \pmssOwnerIdSetFindPredicate('-uid', 1001, [[100000, 65536]]));
    }

    public function testTwoRangePredicate(): void
    {
        $this->assertSame('\\( -gid 1002 -o \\( -gid +99999 -gid -100010 \\) -o \\( -gid +199999 -gid -200020 \\) \\)',
            \pmssOwnerIdSetFindPredicate('-gid', 1002, [[100000, 10], [200000, 20]]));
    }
}
