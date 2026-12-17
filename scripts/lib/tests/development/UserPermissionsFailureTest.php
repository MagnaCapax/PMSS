<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/RecreateUserFixture.php';

class UserPermissionsFailureTest extends TestCase
{
    use RecreateUserFixture;

    public function testFailedRepairCommandsSetExitStatusAndReportFirstFailure(): void
    {
        foreach ([
            [[0], ['find first'], 0, ''],
            [[1], ['find first'], 1, "userPermissions: 1 command(s) failed; first: find first\n"],
            [[0, 1, 1], ['find first', 'find second', 'find third'], 1,
                "userPermissions: 2 command(s) failed; first: find second\n"],
        ] as $case) {
            [$results, $commands, $expectedRc, $expectedStderr] = $case;
            $code = 'function pmssRun(string $command): int { '
                .'$GLOBALS["seen"][] = $command; return array_shift($GLOBALS["results"]); } '
                .'$GLOBALS["results"] = '.var_export($results, true).'; '
                .'require '.var_export($this->pmssRepoPath('scripts/lib/user/permissionsCommands.php'), true).'; '
                .implode(' ', array_map(static function (string $command): string {
                    return 'pmssUserPermissionsRun('.var_export($command, true).');';
                }, $commands))
                .'exit(pmssUserPermissionsResult());';
            $run = $this->pmssExecInlinePhpWithTempStderr($code);

            $this->assertSame($expectedRc, $run['result']['rc']);
            $this->assertSame($expectedStderr, file_get_contents($run['stderrPath']));
        }
    }

    public function testRecreateUserKeepsPermissionRepairAdvisory(): void
    {
        $result = $this->observeRecreate(['failing' => '/scripts/util/userPermissions.php']);
        $steps = $this->recreateSteps($result);
        $this->assertSame(0, $result['exit'], 'a failed permission repair must not abort the rebuild: '.json_encode($result));
        $repair = $this->recreateStepIndex($steps, 'advisory /scripts/util/userPermissions.php');
        $this->assertTrue($repair >= 0, 'the permission repair step must run');
        foreach (['password', 'environment'] as $later) {
            $this->assertTrue($this->recreateStepIndex($steps, $later) > $repair, $later.' must still run after the failed repair');
        }
    }
}
