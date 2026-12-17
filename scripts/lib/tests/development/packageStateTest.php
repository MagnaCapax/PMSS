<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/packageState.php';

class PackageStateTest extends TestCase
{
    public function testDockerPackageVersionDeltaTracksRuntimePackagesOnly(): void
    {
        $before = [
            'containerd.io' => '1',
            'docker-ce' => '1',
            'docker-ce-rootless-extras' => '1',
        ];
        $this->assertFalse(\pmssDockerPackageVersionsChanged($before, $before));

        $containerdChanged = $before;
        $containerdChanged['containerd.io'] = '2';
        $this->assertTrue(\pmssDockerPackageVersionsChanged($before, $containerdChanged));

        $dockerChanged = $before;
        $dockerChanged['docker-ce'] = '2';
        $this->assertTrue(\pmssDockerPackageVersionsChanged($before, $dockerChanged));

        $extrasChanged = $before;
        $extrasChanged['docker-ce-rootless-extras'] = '2';
        $this->assertTrue(\pmssDockerPackageVersionsChanged($before, $extrasChanged));

        $cliOnlyChanged = $before;
        $cliOnlyChanged['docker-ce-cli'] = '2';
        $this->assertFalse(\pmssDockerPackageVersionsChanged($before, $cliOnlyChanged));
    }

}
