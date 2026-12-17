<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/user/rootlessDockerConfig.php';

/**
 * Regression coverage for the rootless-Docker start self-heal: when /run/user/UID is
 * missing, userDocker start must enable linger so logind creates the runtime dir,
 * otherwise the 5-minute checkRootlessDocker watchdog retries forever.
 */
class UserDockerLingerEnsureTest extends TestCase
{
    public function testLingerEnsureCommandsEnableLingerThenStartUserManager(): void
    {
        $this->assertSame([
            "loginctl enable-linger 'fixtur01'",
            'systemctl start user@1057.service',
        ], \pmssUserDockerLingerEnsureCommands('fixtur01', 1057));
    }

    public function testLingerEnsureCommandsShellEscapeUsername(): void
    {
        $this->pmssAssertArraySubsetSame([0 => "loginctl enable-linger 'fixtur01; rm -rf /'", 1 => 'systemctl start user@42.service'],
            \pmssUserDockerLingerEnsureCommands('fixtur01; rm -rf /', 42));
    }

}
