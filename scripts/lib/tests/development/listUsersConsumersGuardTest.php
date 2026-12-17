<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class ListUsersConsumersGuardTest extends TestCase
{
    /**
     * A root cron fed a name like "user; rm -rf /home/*; #" by listUsers.php must only ever see validated names:
     * every cron or utility that calls listUsers.php goes through the shared parser, and none shells out to it itself
     * or re-implements the sanitizing inline.
     */
    public function testHelperConsumersRelyOnSharedManagedUserParser(): void
    {
        $legacyInlineParsers = [
            "array_map('trim', pmssListManagedUsers",
            "array_filter(pmssListManagedUsers('/scripts/listUsers.php'), 'pmssValidateUsername')",
            'pmssManagedUsersSelectFromList(pmssListManagedUsers(',
        ];
        $consumers = [];
        foreach (['scripts/cron', 'scripts/util', 'scripts/lib'] as $directory) {
            foreach ($this->pmssRepoFiles($directory, '/\.php$/') as $path => $entry) {
                if (preg_match('~/(?:tests|testing|devristo|vendor)/~', $path)) continue;
                // Code only: a comment that mentions listUsers.php is not a consumer.
                $source = '';
                foreach (token_get_all((string) file_get_contents($entry->getPathname())) as $token) {
                    if (!is_array($token)) $source .= $token;
                    elseif (!in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) $source .= $token[1];
                }
                $this->assertStringContainsAndOmitsStrings([], $legacyInlineParsers, $source, $path.' should keep pmssListManagedUsers() output as-is ');
                if ($directory === 'scripts/lib' || strpos($source, 'listUsers.php') === false) continue;
                $consumers[] = $path;
                $this->assertSame(1, preg_match('/pmss(?:ListManagedUsers|ManagedUsersSelectFrom|ResourceLogManagedUserUids|UserWatchdogRunService)/', $source), $path.' must use the shared listUsers parsing');
                $this->assertSame(0, preg_match('/(?:exec|shell_exec|system|passthru|popen)\s*\([^;]*listUsers\.php/', $source), $path.' must not shell out to listUsers.php itself');
            }
        }
        $this->assertTrue($consumers !== [], 'the scan found the listUsers consumers');
    }
}
