<?php
/** Verify scheduled RAID-check mdstat observation guards using private fixtures. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';
require_once dirname(__DIR__, 2).'/mdadmCheckarray.php';

class MdadmCheckarrayObservationSafetyTest extends TestCase
{
    private $fixtureRoot;

    protected function pmssTempDirFixtureArguments(): array
    {
        return ['fixtureRoot', 'pmss-mdstat-observation-', 0700];
    }

    /** Corruption anywhere in scripts/lib/mdadmCheckarray/plan.php's read invalidates it. */
    public function testCorruptMdstatKeepsUnreadableFallbackDespitePlausibleArrays(): void
    {
        $healthy = "md0 : active raid1 sda1[0] sdb1[1] [2/2] [UU]\n";
        $degraded = "md1 : active raid1 sdc1[0] [2/1] [U_]\n";
        // Even valid sysfs state must not salvage array selection from a corrupt read.
        $this->pmssWriteRelativeFile($this->fixtureRoot, 'sys/block/md0/md/degraded', "0\n", 0700);
        $this->pmssWriteRelativeFile($this->fixtureRoot, 'sys/block/md1/md/degraded', "1\n", 0700);
        foreach (array_merge(iterator_to_array(\pmssTestingNulInsertions($healthy)), [
            "\0", " \t\0\r\n", " \0".$healthy."\0 ",
            $healthy."unused devices: <none>\0\n", $healthy."\0\n".$degraded,
            $degraded.$healthy."\0"]) as $raw) {
            $path = $this->pmssWriteRelativeFile($this->fixtureRoot, 'mdstat', $raw, 0700);
            $this->assertSame([
                'fallback_all' => true, 'reason' => 'mdstat_unreadable',
                'healthy' => [], 'degraded' => [], 'unknown' => [],
            ], \pmssMdadmCheckarrayPlan($path, $this->fixtureRoot.'/sys/block'));
            $this->assertSame($raw, file_get_contents($path));
        }
    }

    public function testValidObservationsKeepSelectionOrderAndSysfsPrecedence(): void
    {
        $raw = "Personalities : [raid1]\r\n"
            ."md2 : active raid1 sda1[0] [2/1] [U_]\r\n"
            ."md0 : active raid1 sdb1[0] sdc1[1] [2/2] [UU]\r\n"
            ."md3 : active raid1 sdd1[0] [2/1] [U_]\r\n"
            ."md1 : active raid1 sde1[0]\r\nunused devices: <none>\r\n";
        $path = $this->pmssWriteRelativeFile($this->fixtureRoot, 'mdstat', $raw, 0700);
        $this->pmssWriteRelativeFile($this->fixtureRoot, 'sys/block/md2/md/degraded', " 0\n", 0700);
        $this->assertSame([
            'fallback_all' => false, 'reason' => '', 'healthy' => ['md2', 'md0'],
            'degraded' => ['md3'], 'unknown' => ['md1'],
        ], \pmssMdadmCheckarrayPlan($path, $this->fixtureRoot.'/sys/block'));
        $this->assertSame($raw, file_get_contents($path));
    }

    public function testCleanEmptyUnsupportedAndUnavailableReadsKeepTheirReasons(): void
    {
        foreach ([['', false, ''], [" \t\r\n", false, ''],
            ["Personalities : [raid1]\nunused devices: <none>\n", false, ''],
            ["md0 : unsupported format\n", true, 'mdstat_parse_empty']] as [$raw, $fallback, $reason]) {
            $path = $this->pmssWriteRelativeFile($this->fixtureRoot, 'mdstat', $raw, 0700);
            $this->assertSame([
                'fallback_all' => $fallback, 'reason' => $reason,
                'healthy' => [], 'degraded' => [], 'unknown' => [],
            ], \pmssMdadmCheckarrayPlan($path, $this->fixtureRoot.'/sys/block'));
        }
        $this->assertSame([
            'fallback_all' => true, 'reason' => 'mdstat_unreadable',
            'healthy' => [], 'degraded' => [], 'unknown' => [],
        ], \pmssMdadmCheckarrayPlan($this->fixtureRoot.'/missing', $this->fixtureRoot.'/sys/block'));
    }
}
