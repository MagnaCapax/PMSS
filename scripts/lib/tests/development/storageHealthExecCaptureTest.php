<?php
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/storageHealth.php';

class StorageHealthExecCaptureTest extends TestCase
{
    public function testExecCaptureCollectsStdoutAndStderr(): void
    {
        $this->pmssAssertArraySubsetSame(['rc' => 7, 'stdout' => "alpha\n", 'stderr' => "beta\n"], \pmssCommandCapture("printf 'alpha\\n'; printf 'beta\\n' >&2; exit 7", 5));
    }

    public function testExecCaptureReturnsTimeoutCodeAndKeepsPartialStdout(): void
    {
        // A 3 s deadline gives a busy host time to print 'before'; the command would block for 30 s, so 'after' never appears.
        $result = \pmssCommandCapture("printf 'before\\n'; sleep 30; printf 'after\\n'", 3);

        $this->assertEquals(124, $result['rc']);
        $this->assertStringContainsAndOmitsStrings(["before\n"],
            ["after\n" => 'Timed out command should not report output produced after termination'], $result['stdout']);
    }

    public function testExecCaptureReturnsShellFailureCodeForMissingCommand(): void
    {
        $result = \pmssCommandCapture('command_that_should_not_exist_pmss', 5);

        $this->assertEquals(127, $result['rc']);
        $this->assertTrue($result['stderr'] !== '');
    }
}
