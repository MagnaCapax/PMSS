<?php
namespace PMSS\Tests;

require_once __DIR__.'/DelugeAppTestCase.php';

class DelugeLegacyPipDependencyCommandTest extends DelugeAppTestCase
{
    /**
     * Ensure Debian 10 dependency command keeps pyasn1 pinned.
     */
    public function testCommandIncludesPinnedPyasn1Requirement(): void
    {
        $command = \pmssBuildCommand('pip', array_merge(['install'], \pmssDelugeLegacyPipDependencyPackages()));

        $this->assertStringContainsString("'pyasn1==0.4.6'", $command);
    }

    /**
     * Ensure dependency command does not request global package upgrades.
     */
    public function testCommandDoesNotUseUpgradeFlag(): void
    {
        $command = \pmssBuildCommand('pip', array_merge(['install'], \pmssDelugeLegacyPipDependencyPackages()));

        $this->assertStringNotContainsString("'--upgrade'", $command);
    }

    /**
     * Keep the dependency list free from accidental duplicates.
     */
    public function testDependencyPackageListHasNoDuplicates(): void
    {
        $packages = \pmssDelugeLegacyPipDependencyPackages();

        $this->assertTrue($packages !== []);
        $this->assertEquals(count($packages), count(array_unique($packages)));
    }
}
