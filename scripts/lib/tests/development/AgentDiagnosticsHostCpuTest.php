<?php
/** The system.cpu_steal and system.balloon_held_mib diagnostics reads, run as the catalog writes them. */
namespace PMSS\Tests\Development;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/agentDiagnostics.php';

use PMSS\Tests\TestCase;

final class AgentDiagnosticsHostCpuTest extends TestCase
{
    /** @return array|string */
    private function probe(string $name, string $iostatPath = '/nonexistent')
    {
        $spec = \pmssAgentDiagnosticsSectionSpecs()['system'][$name];
        $spec['command'] = str_replace(['/var/run/pmss/iostat', '/scripts/lib/update/systemPrep/hostEnvironment.php'],
            [$iostatPath, dirname(__DIR__, 2).'/update/systemPrep/hostEnvironment.php'], $spec['command']);
        return \pmssAgentDiagnosticsSpecCollect($spec);
    }

    public function testStealComesFromTheNewestIostatSample(): void
    {
        $dir = $this->pmssMakeNamedTempDir('pmss-agent-steal-');
        // The keys diskIostat writes, values from a guest whose host withheld CPU.
        $sample = ['diskUtil' => 99.9, 'psiFullAvg300' => 17.43, 'time' => 1796496780,
            'cpuIowaitPct' => 3.2, 'cpuBusyPct' => 40.1, 'cpuStealPct' => 37.0, 'cpuIdlePct' => 19.7];
        file_put_contents($dir.'/iostat', serialize($sample));
        $got = $this->probe('cpu_steal', $dir.'/iostat');
        // json_encode may print 37.0 as 37 (serialize_precision), so the value is compared as a number.
        $this->assertSame(['steal_pct', 'time'], array_keys($got));
        $this->assertTrue(is_numeric($got['steal_pct']) && (float) $got['steal_pct'] === 37.0);
        $this->assertSame(1796496780, $got['time']);
    }

    public function testMissingOrForeignSampleGivesNulls(): void
    {
        $dir = $this->pmssMakeNamedTempDir('pmss-agent-steal-');
        $nulls = ['steal_pct' => null, 'time' => null];
        $this->assertSame($nulls, $this->probe('cpu_steal', $dir.'/missing'));
        // A serialized object is never instantiated; it reads as no sample.
        file_put_contents($dir.'/iostat', serialize((object) ['cpuStealPct' => 50.0, 'time' => 1]));
        $this->assertSame($nulls, $this->probe('cpu_steal', $dir.'/iostat'));
        file_put_contents($dir.'/iostat', serialize(['cpuStealPct' => null, 'time' => 1]));
        $this->assertSame($nulls, $this->probe('cpu_steal', $dir.'/iostat'));
    }

    public function testBalloonComesFromTheSharedReader(): void
    {
        $this->pmssWithEnv(['PMSS_BALLOON_HELD_MIB' => '21550'], function (): void {
            $this->assertSame('21550', $this->probe('balloon_held_mib'));
        });
    }
}
