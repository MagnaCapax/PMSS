<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

final class PikkumiesContractTest extends TestCase
{
    /** Host-owned activation markers must never enter the tracked snapshot. */
    public function testNoEnabledMarkerIsTracked(): void
    {
        // Read the shipped tree itself, so the check runs the same in a checkout and on a host that has no .git.
        $this->assertSame([], glob(dirname(__DIR__, 4).'/etc/seedbox/config/*.enabled') ?: [], 'activation markers are owned by the host and are never shipped');
    }
}
