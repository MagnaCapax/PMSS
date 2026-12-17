<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class RootCronXargsConflictTest extends TestCase
{
    public function testRootCronDoesNotMixXargsReplaceWithMaxArgs(): void
    {
        $contents = $this->pmssReadRepoFile('etc/seedbox/config/root.cron');

        $this->assertFalse(
            preg_match('/\|xargs\s+-n1\s+-I\'\{1\}\'/m', $contents) === 1,
            'root.cron should not combine xargs max-args with replace mode in ionice or renice process scheduling lines'
        );
    }
}
