<?php
/** Verify liveStatsLog.php projects the same private marker caps FireQOS consumes, keeping ordinary samples unchanged. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/liveStats.php';

class TrafficRingWriterTest extends TestCase
{
    public function testWriterAndFireqosShareCapsForPresentEmptyMalformedAndAbsentMarkers(): void
    {
        $root = $this->pmssMakeTempDir('pmss-throttle-writer-');
        $managed = ['fixtur01' => 61001, 'fixtur02' => 61002, 'fixtur03' => 61003,
            'fixtur04' => 61004, 'fixtur05' => 61005];
        foreach (['fixtur01' => "25\n", 'fixtur02' => '', 'fixtur03' => 'bad', 'fixtur04' => "0\n"] as $user => $cap) {
            $path = $this->pmssWriteFile($root.'/'.$user.'.enabled', $cap);
            $this->assertTrue(touch($path, 1000));
        }
        $source = $this->pmssReadRepoFile('scripts/cron/liveStatsLog.php');
        $start = strpos($source, 'foreach ($managed as $user => $uid)');
        $end = strpos($source, '// A deleted account');
        $this->assertTrue($start !== false && $end > $start);
        $loop = substr($source, $start, $end - $start);
        $result = $this->pmssRunInlinePhpJson(<<<'PHP'
namespace TrafficRingWriterFixture;
function pmssLiveStatsRingRead($path) { return []; }
function pmssLiveStatsUserSample($user, $now, $logs, $last) {
    return \pmssLiveStatsUserSample($user, $now, $GLOBALS['root'].'/logs', $last);
}
function pmssWriteManagedFile($path, $json, $owner, $group, $mode) {
    $GLOBALS['writes'][basename($path, '.json')] = [json_decode($json, true)['samples'][0], $owner, $group, $mode];
    return true;
}
function shell_exec($command) { return "61001\n"; }
PHP
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/liveStats.php'), true).';'
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/network/fireqos.php', 'TrafficRingWriterFixture')
            .'$root = $limitStateDir = '.var_export($root, true).';'
            .'$managed = '.var_export($managed, true).';'
            .'$userDir = "/fixture/live"; $now = 2000; $network = ["throttle" => ["max" => 90]];'
            .'$GLOBALS["writes"] = [];'.$loop.<<<'PHP'
$caps = networkFireqosUserCaps($network, array_keys($managed));
echo json_encode([$GLOBALS['writes'], $caps]);
PHP, ['PMSS_TEST_MODE' => '1', 'PMSS_TRAFFIC_LIMIT_STATE_DIR' => $root]);
        foreach ($managed as $user => $uid) {
            $cap = $user === 'fixtur05' ? null : ($user === 'fixtur01' ? 25 : 90);
            $sample = ['t' => 2000, 'cpu' => 0, 'mem' => 0, 'tx' => 0, 'rx' => 0];
            if ($cap !== null) $sample += ['thr' => $cap, 'thr_mtime' => 1000];
            $this->assertSame([$sample, 'root', $user, 0640], $result[0][$user]);
            $this->assertSame(['uid' => 61001, 'cap' => $cap], $result[1][$user]);
        }
        $this->pmssAssertRepoFileContainsString('scripts/cron/liveStatsLog.php', "pmssEnsureSafeDir(\$userDir, 0711)");
    }
}
