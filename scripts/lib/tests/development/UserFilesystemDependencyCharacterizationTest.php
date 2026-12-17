<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/user/identity.php';

class UserFilesystemDependencyCharacterizationTest extends TestCase
{
    public function testCliUsernameNormalizationAcceptsOnlyValidAccountNames(): void
    {
        $this->assertSame('alice', \pmssRequireCliUsername(' Alice ', 'test', 'Invalid username %s'));
        // A name that cannot be an account name stops the script with the caller's message, before the next statement.
        foreach (['../etc', 'a;b', 'root user', ''] as $raw) {
            $run = $this->pmssExecInlinePhp('require_once '.var_export($this->pmssRepoPath('scripts/lib/user/identity.php'), true)
                .'; pmssRequireCliUsername('.var_export($raw, true).', "test", "Invalid username %s"); echo "reached";');
            $this->assertStringContainsString('Invalid username', $run['output'], $raw);
            $this->assertStringNotContainsString('reached', $run['output'], $raw);
        }
    }
}
