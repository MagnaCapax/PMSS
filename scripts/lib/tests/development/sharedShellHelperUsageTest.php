<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class SharedShellHelperUsageTest extends TestCase
{
    public function testShellRunnerRejectsEmptyCommandBeforePassthru(): void
    {
        $output = $this->pmssRunRepoInlinePhpRequire('scripts/lib/shell.php',
            'echo pmssRun("   ", true);', [], '2>&1', true);

        $this->assertEquals("Command failed (rc=1): empty command\n1", trim($output));
    }

}
