<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class SharedShellHelperUsageTest extends TestCase
{
    public function testShellRunnerRejectsEmptyCommandBeforePassthru(): void
    {
        $shellLib = var_export($this->pmssRepoPath('scripts/lib/shell.php'), true);
        $output = $this->pmssRunInlinePhp(
            'require_once '.$shellLib.'; echo pmssRun("   ", true);',
            [],
            '2>&1'
        );

        $this->assertEquals("Command failed (rc=1): empty command\n1", trim($output));
    }

}
