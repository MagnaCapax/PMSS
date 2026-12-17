<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class ProcessSnapshotCronTest extends TestCase
{
    public function testProcessSnapshotCronContractsRemainWired(): void
    {
        $this->pmssAssertRepoFileContainsString('etc/seedbox/config/root.cron', '/scripts/cron/processSnapshot.php');
        $this->pmssAssertRepoFileContainsAllStrings('etc/seedbox/config/template.logrotate.pmss',
            ['/var/log/pmss/process-snapshot.log', 'weekly', 'rotate 520', 'compress', 'delaycompress', 'create 0600 root root']);
    }
}
