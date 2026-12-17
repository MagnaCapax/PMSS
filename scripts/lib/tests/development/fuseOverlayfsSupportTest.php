<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/distUpgrade.php';

class FuseOverlayfsSupportTest extends TestCase
{
    public function testFuseOverlayfsContractsStayCentralized(): void
    {
        $this->assertSame('apt-get install -y -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold fuse-overlayfs', \pmssDistUpgradeAptCommand('', 'install', 'fuse-overlayfs'));
    }

    /** After a dist-upgrade fuse-overlayfs is installed only when rootless Docker is configured, it is missing and apt can supply it. */
    public function testDistUpgradeInstallsFuseOverlayfsOnlyWhereRootlessDockerNeedsIt(): void
    {
        $script = 'namespace FuseOverlayfsFixture; require '.var_export($this->pmssRepoPath('scripts/lib/update/distUpgrade.php'), true).'; '
            .'function glob($pattern) { return $GLOBALS["case"]["configs"] ? ["/home/fixtur01/.config/docker/daemon.json"] : []; } '
            .'function pmssPackageStatus($package) { return $GLOBALS["case"]["installed"] ? "install ok installed" : ""; } '
            .'function pmssDistUpgradeAptEnv($interactive) { return ["", false]; } '
            .'function logMessage($message) { $GLOBALS["logs"][] = $message; } '
            .'function runCommand($command, $stream = false, $timeout = null, $tty = false) { $GLOBALS["commands"][] = $command; '
            .'return strpos($command, "apt-cache") === 0 ? ($GLOBALS["case"]["cache"] ? 0 : 1) : ($GLOBALS["case"]["install"] ? 0 : 100); } '
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/update/distUpgrade/docker.php', 'FuseOverlayfsFixture')
            .'$cases = ["old release" => ["to" => "10", "configs" => true, "installed" => false, "cache" => true, "install" => true], '
            .'"no rootless docker" => ["to" => "12", "configs" => false, "installed" => false, "cache" => true, "install" => true], '
            .'"already installed" => ["to" => "12", "configs" => true, "installed" => true, "cache" => true, "install" => true], '
            .'"not in apt cache" => ["to" => "12", "configs" => true, "installed" => false, "cache" => false, "install" => true], '
            .'"installed now" => ["to" => "12", "configs" => true, "installed" => false, "cache" => true, "install" => true], '
            .'"install fails" => ["to" => "12", "configs" => true, "installed" => false, "cache" => true, "install" => false]]; '
            .'$out = []; foreach ($cases as $name => $case) { $GLOBALS["case"] = $case; $GLOBALS["commands"] = $GLOBALS["logs"] = []; '
            .'pmssEnsureFuseOverlayfsAfterDistUpgrade($case["to"]); $out[$name] = [$GLOBALS["commands"], $GLOBALS["logs"]]; } echo json_encode($out);';
        $result = $this->pmssRunInlinePhpJson($script);
        $install = 'apt-get install -y -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold fuse-overlayfs';
        $this->assertSame([], $result['old release'][0]);
        $this->assertSame([], $result['no rootless docker'][0]);
        $this->assertSame([], $result['already installed'][0]);
        $this->assertSame(1, count($result['not in apt cache'][0]), 'only the apt-cache probe runs');
        $this->assertStringContainsString('[WARN]', implode("\n", $result['not in apt cache'][1]));
        $this->assertSame($install, end($result['installed now'][0]));
        $this->assertStringNotContainsString('[WARN]', implode("\n", $result['installed now'][1]));
        $this->assertSame($install, end($result['install fails'][0]));
        $this->assertStringContainsString('[WARN] dist-upgrade: failed to install fuse-overlayfs', implode("\n", $result['install fails'][1]));
    }
}
