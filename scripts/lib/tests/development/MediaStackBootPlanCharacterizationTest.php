<?php
/** Lock media-stack relaunch records, selection order and decision probe order. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

final class MediaStackBootPlanCharacterizationTest extends TestCase
{
    /** Load scripts/lib/mediaStackBootRelaunch.php with its plan module, or the unsplit baseline. */
    private function plans(array $cases, bool $traceDates = false): array
    {
        $module = 'mediaStackBootPlan.php';
        return $this->pmssRunInlinePhpJson(\PMSS\Testing\ProcessFixture\source('MediaStackBootPlanFixture', ['operationObserve']).<<<'PHP'
function strtotime($timestamp) {
    if ($GLOBALS['traceDates']) $GLOBALS['events'][] = ['timestamp', $timestamp];
    return \strtotime($timestamp);
}
function pmssUserServicesParked($user, $root) {
    $GLOBALS['events'][] = ['parked', $user, $root];
    return $GLOBALS['parked'];
}
function rtorrentProcessStaggerDelay($user, $max) {
    $GLOBALS['events'][] = ['delay', $user, $max];
    return 30;
}
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/mediaStackBootRelaunch.php',
            'MediaStackBootPlanFixture', is_file(__DIR__.'/../../'.$module) ? [$module] : [])
            .'$GLOBALS["traceDates"] = '.var_export($traceDates, true).';'
            .'$cases = '.var_export($cases, true).';'.<<<'PHP'
$results = [];
$installed = ['radarr' => [], 'sonarr' => [], 'jellyfin' => []];
foreach ($cases as [$previous, $boot, $parked]) {
    $GLOBALS['parked'] = $parked;
    $results[] = operationObserve(__NAMESPACE__.'\\pmssMediaStackBootRelaunchPlan',
        ['fixtur01', '/fixture/home', $previous, $installed, $boot]);
}
echo json_encode($results);
PHP);
    }

    public function testFullPlansKeepEveryDecisionBoundaryAndRecordShape(): void
    {
        $old = ['timestamp' => '1970-01-01T00:01:40+00:00', 'apps' => [
            'sonarr' => ['state' => 'stopped'], 'radarr' => ['state' => 'running'], 'jellyfin' => ['state' => 'failed']]];
        $boot = ['bootId' => 'boot-current', 'now' => 1000, 'uptime' => 100.0];
        $pending = ['bootId' => 'boot-current', 'apps' => ['sonarr', 'radarr', 'sonarr', 'unknown', 7], 'done' => false];
        $done = $pending + ['skipped' => 'legacy-note'];
        $done['done'] = 'yes';
        $fresh = array_replace($old, ['timestamp' => '1970-01-01T00:15:00+00:00']);
        $cases = [
            [$old, array_replace($boot, ['bootId' => '']), false],
            [[], $boot, false], [$fresh, $boot, false], [$old, $boot, false], [$old, $boot, true],
            [$old, array_replace($boot, ['uptime' => 29.0]), false],
            [$old, array_replace($boot, ['uptime' => 30.0]), false],
            [['relaunch' => $pending], $boot, false], [['relaunch' => $done], $boot, true],
            [array_replace($old, ['apps' => ['radarr' => ['state' => 'off'], 'sonarr' => 'running']]), $boot, true],
            [array_replace($old, ['relaunch' => array_replace($pending, ['bootId' => 'old-boot', 'apps' => ['jellyfin']])]), $boot, false],
            [array_replace($fresh, ['relaunch' => array_replace($pending, ['bootId' => 'old-boot'])]), $boot, false],
        ];
        $empty = ['record' => ['bootId' => 'boot-current', 'apps' => [], 'done' => true], 'action' => 'none', 'apps' => []];
        $launch = ['record' => ['bootId' => 'boot-current', 'apps' => ['radarr', 'sonarr'], 'done' => true],
            'action' => 'launch', 'apps' => ['radarr', 'sonarr']];
        $wait = ['record' => ['bootId' => 'boot-current', 'apps' => ['radarr', 'sonarr'], 'done' => false], 'action' => 'none', 'apps' => []];
        $parked = ['record' => ['bootId' => 'boot-current', 'apps' => ['radarr', 'sonarr'], 'done' => true, 'skipped' => 'suspended'],
            'action' => 'suspended', 'apps' => ['radarr', 'sonarr']];
        $probes = [['parked', 'fixtur01', '/fixture/home'], ['delay', 'fixtur01', 300]];
        $this->assertSame([
            [['record' => null, 'action' => 'none', 'apps' => []], []], [$empty, []], [$empty, []], [$launch, $probes],
            [$parked, [$probes[0]]], [$wait, $probes], [$launch, $probes], [$launch, $probes],
            [['record' => ['bootId' => 'boot-current', 'apps' => ['radarr', 'sonarr'], 'done' => true, 'skipped' => 'legacy-note'],
                'action' => 'none', 'apps' => []], []], [$empty, []],
            [['record' => ['bootId' => 'boot-current', 'apps' => ['jellyfin'], 'done' => true], 'action' => 'launch', 'apps' => ['jellyfin']], $probes],
            [$empty, []],
        ], $this->plans($cases));
    }

    public function testMalformedRecordsAndSelectionsKeepLegacyEmptyFallbacks(): void
    {
        $cases = [];
        foreach ([null, false, 1, 'running', []] as $value) {
            $cases[] = [['timestamp' => [], 'apps' => $value, 'relaunch' => $value], ['bootId' => 'boot-current'], false];
            $cases[] = [['relaunch' => ['bootId' => 'boot-current', 'apps' => $value, 'done' => false]], ['bootId' => 'boot-current'], false];
        }
        $expected = [['record' => ['bootId' => 'boot-current', 'apps' => [], 'done' => true], 'action' => 'none', 'apps' => []], []];
        $this->assertSame(array_fill(0, count($cases), $expected), $this->plans($cases));
    }

    public function testCorruptTimestampsNeverReachDateParsingOrRelaunchProbes(): void
    {
        $old = '1970-01-01T00:01:40+00:00';
        $boot = ['bootId' => 'boot-current', 'now' => 1000, 'uptime' => 100.0];
        $cases = [];
        foreach ([null, false, true, 100, 100.5, [], [$old], "\0", "\0".$old, $old."\0",
            "1970-01-01\0T00:01:40+00:00", $old."\0ignored", " \0".$old."\0\n"] as $timestamp) {
            // Both a missing record and another boot's pending selection need trustworthy dates.
            foreach ([null, ['bootId' => 'old-boot', 'apps' => ['sonarr'], 'done' => false]] as $record) {
                $cases[] = [['timestamp' => $timestamp, 'apps' => ['sonarr' => ['state' => 'running']],
                    'relaunch' => $record], $boot, false];
            }
        }
        $empty = ['record' => ['bootId' => 'boot-current', 'apps' => [], 'done' => true], 'action' => 'none', 'apps' => []];
        $this->assertSame(array_fill(0, count($cases), [$empty, []]), $this->plans($cases, true));
    }

    public function testTextDatesAndSameBootRecordsKeepTheirDecisionPrecedence(): void
    {
        $boot = ['bootId' => 'boot-current', 'now' => 1000, 'uptime' => 100.0];
        $cases = $expected = [];
        $empty = ['record' => ['bootId' => 'boot-current', 'apps' => [], 'done' => true], 'action' => 'none', 'apps' => []];
        $launch = ['record' => ['bootId' => 'boot-current', 'apps' => ['sonarr'], 'done' => true],
            'action' => 'launch', 'apps' => ['sonarr']];
        $probes = [['parked', 'fixtur01', '/fixture/home'], ['delay', 'fixtur01', 300]];
        foreach (['1970-01-01T00:01:40+00:00', ' 1970-01-01T00:01:40+00:00 ',
            '1970-01-01T00:15:00+00:00', '1970-01-01T00:15:01+00:00', '', 'invalid-date'] as $index => $timestamp) {
            $cases[] = [['timestamp' => $timestamp, 'apps' => ['sonarr' => ['state' => 'running']]], $boot, false];
            $expected[] = [$index < 2 ? $launch : $empty,
                array_merge([['timestamp', $timestamp]], $index < 2 ? $probes : [])];
        }
        foreach ([false, true] as $done) {
            $cases[] = [['timestamp' => "corrupt\0date", 'relaunch' => [
                'bootId' => 'boot-current', 'apps' => ['sonarr'], 'done' => $done]], $boot, false];
            $expected[] = [$done ? array_replace($launch, ['action' => 'none', 'apps' => []]) : $launch,
                $done ? [] : $probes];
        }
        $this->assertSame($expected, $this->plans($cases, true));
    }
}
