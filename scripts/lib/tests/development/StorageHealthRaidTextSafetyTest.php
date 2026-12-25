<?php
/** Verify raw-text guards in scripts/lib/storageHealth/raidParse.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';
require_once dirname(__DIR__, 2).'/storageHealth/raidParse.php';
require_once dirname(__DIR__, 2).'/mdadmCheckarray/plan.php';

class StorageHealthRaidTextSafetyTest extends TestCase
{
    public function testCorruptInventoryCannotSelectEvenIntactNeighbouringArrays(): void
    {
        $row = "md1 : active raid1 sda1[0] sdb1[1] [2/2] [UU]\n";
        foreach (array_merge(iterator_to_array(\pmssTestingNulInsertions($row)),
            ["\0", " \0".$row."\0\t", $row." recovery = 7.5%\0\n", $row."unused\0text\n"]) as $raw) {
            $this->assertSame([], \pmssStorageHealthRaidEntriesParse($raw, 'fixture'));
            $this->assertSame([], \pmssStorageHealthRaidEntriesParse($row.$raw.$row, 'fixture'));
        }
    }

    public function testCorruptDetailsRemainUnknownEvenWithMissingMembers(): void
    {
        foreach (['[2/2] [UU]', '[2/1] [U_]', '[2/2] [U_]',
            '['.PHP_INT_MAX.'0/1] [U_]', '[0002/02] [UU]'] as $detail) {
            foreach (array_merge(iterator_to_array(\pmssTestingNulInsertions($detail)),
                [" \0".$detail."\0\t", 'sda1[0]'."\0 ".$detail, $detail." unused\0text"]) as $raw) {
                $this->assertSame(null, \pmssStorageHealthRaidDetailDegradedState($raw));
            }
        }
    }

    public function testCleanDetailsRetainMemberBitmapAndIntegerBoundaryPolicy(): void
    {
        foreach ([['[2/2] [UU]', false], ['[2/1] [UU]', true], ['[2/2] [U_]', true],
            ['[0002/02] [UU]', false], ['['.PHP_INT_MAX.'/'.PHP_INT_MAX.'] [UU]', false],
            ['['.PHP_INT_MAX.'0/1] [UU]', null], ['['.PHP_INT_MAX.'0/1] [U_]', true],
            ['', null], ['unrecognized', null]] as [$detail, $expected]) {
            $this->assertSame($expected, \pmssStorageHealthRaidDetailDegradedState($detail));
            $this->assertSame($expected, \pmssStorageHealthRaidDetailDegradedState(" \t".$detail."\r\n"));
        }
    }

    public function testCleanInventoriesKeepPayloadOrderAndRepeatedActivityFindings(): void
    {
        $activity = 'recovery = 7.5% finish=60.0min speed=2000K/sec';
        $text = "md1 : active raid1 sda1[0] sdb1[1] [2/2] [UU]\n".
            "md2 : active raid1 sdc1[0] [2/1] [U_]\n ".$activity."\n ".$activity."\n";
        $expected = [
            ['timestamp' => 'fixture', 'kind' => 'raid', 'array' => 'md1', 'level' => 'raid1',
                'state' => 'active', 'detail' => 'sda1[0] sdb1[1] [2/2] [UU]', 'ok' => true,
                'severity' => 'ok', 'flags' => []],
            ['timestamp' => 'fixture', 'kind' => 'raid', 'array' => 'md2', 'level' => 'raid1',
                'state' => 'active', 'detail' => 'sdc1[0] [2/1] [U_]', 'ok' => false,
                'severity' => 'fail', 'flags' => ['degraded', 'rebuild_in_progress', 'rebuild_in_progress'],
                'operation' => 'recovery', 'resync' => $activity],
        ];
        foreach ([$text, " \t".$text, str_replace("\n", "\r\n", $text)] as $raw) {
            $entries = \pmssStorageHealthRaidEntriesParse($raw, 'fixture');
            // Strict arrays check values; encoded text also pins field order for JSONL consumers.
            $this->assertSame($expected, $entries);
            $this->assertSame(json_encode($expected), json_encode($entries));
        }
        foreach (['', " \t\r\n", 'Personalities : [raid1]'] as $raw) {
            $this->assertSame([], \pmssStorageHealthRaidEntriesParse($raw, 'fixture'));
        }
    }

    /** Run both delivery contexts independently, with only the customer read boundary stubbed. */
    private function parseBoth(string $raw): array
    {
        $customer = $this->pmssRunRepoInlinePhpRequireJson('etc/skel/www/storageHealthRaid.php',
            'function pmssCustomerFileRead($path, $rejectNul) { return '.var_export($raw, true).'; }'
            .'echo json_encode(pmssStorageHealthSnapshotRaid("fixture"));');
        $operator = \pmssStorageHealthRaidEntriesParse($raw, 'fixture');
        $this->assertSame($operator, $customer, 'operator and customer mdstat observations must agree');
        return $operator;
    }

    public function testRaid10ActivityStaysWithItsArray(): void
    {
        foreach (['check', 'resync', 'recovery', 'reshape'] as $operation) {
            foreach (["\n", "\r\n"] as $eol) {
                $raw = implode($eol, [
                    'md1 : active raid1 sda1[0] sdb1[1]', '  1024 blocks [2/2] [UU]',
                    'md10 : active raid10 sdc1[0] sdd1[1] sde1[2] sdf1[3]',
                    '  2048 blocks super 1.2 512K chunks 2 near-copies [4/4] [UUUU]',
                    '  '.$operation.' = 7.5% finish=60.0min speed=2000K/sec',
                    'md2 : active raid5 sdg1[0] sdh1[1] sdi1[2]', '  2048 blocks [3/3] [UUU]',
                ]);
                $entries = $this->parseBoth($raw);
                $this->assertSame(['md1', 'md10', 'md2'], array_column($entries, 'array'));
                $this->assertSame(['raid1', 'raid10', 'raid5'], array_column($entries, 'level'));
                $this->assertSame([[], ['rebuild_in_progress'], []], array_column($entries, 'flags'));
                $this->assertSame([$operation], array_column($entries, 'operation'));
            }
        }
    }

    public function testMemberSummaryLinesRetainDegradationWithoutChangingHeaderDetail(): void
    {
        foreach (['raid1', 'raid5', 'raid6', 'raid10'] as $level) {
            foreach (['[2/2] [UU]' => false, '[2/1] [U_]' => true, '[2/2] [U_]' => true,
                '[0002/02] [UU]' => false, 'unrecognized' => false] as $summary => $degraded) {
                $entries = $this->parseBoth('md1 : active '.$level." sda1[0] sdb1[1]\n"
                    .'  1024 blocks '.$summary."\n  1024 blocks ".$summary);
                $this->assertSame($degraded ? ['degraded'] : [], $entries[0]['flags']);
                $this->assertSame($degraded ? 'fail' : 'ok', $entries[0]['severity']);
                $this->assertSame('sda1[0] sdb1[1]', $entries[0]['detail']);
            }
        }
    }

    public function testUnparsedArrayHeadersStopContinuationFromLeakingToPreviousArray(): void
    {
        foreach (['active linear sdx1[0]', 'inactive sdx1[0]', 'active raidX sdx1[0]', 'active raid10'] as $header) {
            $entries = $this->parseBoth("md1 : active raid1 sda1[0] sdb1[1]\n"
                .'md9 : '.$header."\n  1024 blocks [2/1] [U_]\n recovery = 7.5%\n"
                ."md2 : active raid1 sdc1[0] sdd1[1]\n resync = 1.0%");
            $this->assertSame(['md1', 'md2'], array_column($entries, 'array'));
            $this->assertSame([[], ['rebuild_in_progress']], array_column($entries, 'flags'));
            $this->assertSame(['resync'], array_column($entries, 'operation'));
        }
    }

    public function testCheckarrayDetailFallbackKeepsCorruptObservationsUnknown(): void
    {
        foreach (['[2/2] [UU]', '[2/1] [U_]', '[2/2] [U_]',
            '['.PHP_INT_MAX.'0/1] [UU]', '['.PHP_INT_MAX.'0/1] [U_]'] as $detail) {
            // Empty sysfs root explicitly disables all file reads in this existing fallback seam.
            foreach (array_merge(iterator_to_array(\pmssTestingNulInsertions($detail)), [$detail." ignored\0text"]) as $raw) {
                $this->assertSame(null, \pmssMdadmCheckarrayEntryDegradedState(
                    ['array' => 'md1', 'detail' => $raw], ''
                ));
            }
        }
        foreach ([['[2/2] [UU]', false], ['[2/1] [U_]', true], ['unknown', null]] as [$detail, $expected]) {
            $this->assertSame($expected, \pmssMdadmCheckarrayEntryDegradedState(
                ['array' => 'md1', 'detail' => $detail], ''
            ));
        }
    }
}
