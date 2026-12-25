<?php
/** The pinned file, the package dpkg records from it and the names the update step queries and boots must agree. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/systemPrep/kernelPin.php';

class KernelPinIdentityTest extends TestCase
{
    /**
     * Debian names a package file <package>_<version>_<architecture>.deb, and dpkg records exactly that package and version.
     *
     * @return array{0:string,1:string} package and version that installing the pinned file records
     */
    private function recordedByInstallingThePinnedFile(): array
    {
        $this->assertSame(1, preg_match(
            '#^https://pulsedmedia\.com/remote/pkg/(?<package>[^_/]+)_(?<version>[^_/]+)_amd64\.deb$#D',
            PMSS_KERNEL_PIN_URL, $parts
        ), 'the pin URL is a package file on the package mirror');
        return [$parts['package'], $parts['version']];
    }

    public function testTheNextUpdateSeesTheInstalledPinnedFileAsInstalled(): void
    {
        list($package, $version) = $this->recordedByInstallingThePinnedFile();
        // dpkg answers for the package the file carried and for no other; the step asks about PMSS_KERNEL_PIN_PACKAGE.
        $asked = $package === PMSS_KERNEL_PIN_PACKAGE;
        $plan = \pmssPinnedKernelPlan([
            'distro' => ['name' => 'debian', 'version' => 12],
            'status' => $asked ? 'install ok installed' : '', 'version' => $asked ? $version : '',
            'hold' => null, 'dkms' => [], 'bootFree' => 2000 * 1048576, 'rootFree' => 2000 * 1048576,
            'bpfPlanner' => true,
        ]);
        $this->assertSame('skip', $plan['action'], 'a stale constant would reinstall the 136 MB image at every update');
        $this->assertStringContainsString('already installed', $plan['reason']);
    }

    public function testTheKernelImagePackageShipsTheFilesTheBootStepReads(): void
    {
        // A kernel image package linux-image-<release> ships /boot/vmlinuz-<release> and /boot/config-<release>.
        $this->assertSame('linux-image-'.PMSS_KERNEL_PIN_RELEASE, PMSS_KERNEL_PIN_PACKAGE);
        $this->assertSame(1, preg_match('/^[0-9a-f]{64}$/D', PMSS_KERNEL_PIN_SHA256), 'the committed hash is a SHA-256');
    }
}
