<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/systemPrep.php';

class MemoryGuardrailsEdgeCasesTest extends TestCase
{
    public function testLowRamFloorsAreApplied(): void
    {
        $content = $this->pmssSystemdSliceRender([
            'v2Template' => "[Slice]\nMemoryHigh=%%USER_CGROUP_MEMORY_HIGH%%M\nMemoryMax=%%USER_CGROUP_MEMORY_MAX%%M\n",
            'totalMemMiB' => 512,
        ]);
        preg_match('/MemoryHigh=(\d+)M/', $content, $m1);
        preg_match('/MemoryMax=(\d+)M/', $content, $m2);
        $this->assertTrue(((int) $m1[1]) >= 250, 'MemoryHigh floor not enforced');
        $this->assertTrue(((int) $m2[1]) <= (int) floor(512 * 0.95), 'MemoryMax cap not enforced');
    }
}
