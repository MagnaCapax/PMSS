<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';

/** Exercise the real installer with recorded paths and no package or network operations. */
class IprangeInstallerTest extends LibraryFixtureTestCase
{
    public function testExistingDistroAndLocalBinariesPreventSourceBuilds(): void
    {
        foreach ([['/usr/bin/iprange'], ['/usr/local/bin/iprange'],
            ['/usr/bin/iprange', '/usr/local/bin/iprange']] as $paths) {
            $result = $this->fixture($paths);
            $this->pmssAssertArraySubsetSame(['builds' => [], 'packages' => [], 'logs' => []], $result);
        }
    }

    public function testPackagePhaseGateStillPrecedesAllProbes(): void
    {
        $result = $this->fixture(['/usr/bin/iprange'], false);
        $this->pmssAssertArraySubsetSame(['paths' => [], 'packages' => [], 'builds' => [],
            'logs' => ['[WARN] Skipping iprange build: package phase not complete']], $result);
    }

    public function testMissingToolchainStillPreventsSourceBuilds(): void
    {
        foreach (['build-essential', 'gcc', 'make', 'gawk'] as $missing) {
            $result = $this->fixture([], true, $missing);
            $this->pmssAssertArraySubsetSame(['builds' => [],
                'logs' => ['[WARN] Skipping iprange build: missing toolchain packages '.$missing]], $result);
        }
    }

    public function testAbsentBinariesStillUseThePinnedSourceInstaller(): void
    {
        $result = $this->fixture([]);
        $this->pmssAssertArraySubsetSame([
            'paths' => ['/usr/local/bin/iprange', '/usr/bin/iprange'],
            'packages' => ['build-essential', 'gcc', 'make', 'gawk'], 'builds' => [[
                'iprange 1.0.4 source',
                'https://github.com/firehol/iprange/releases/download/v1.0.4/iprange-1.0.4.tar.xz',
                'e138d18974fb65674e5ea53da1ffbdde19704208e5114cc6b32d01db3ce1d567',
                'iprange-1.0.4.tar.xz', 'iprange-1.0.4', 'Building iprange from source',
                ["cd 'iprange-1.0.4'", './configure', 'make -j6', 'make install'],
            ]], 'logs' => [],
        ], $result);
    }

    /** Stub only the installer boundaries; the original top-level return flow still runs. */
    private function fixture(array $paths, bool $ready = true, string $missing = ''): array
    {
        $script = $this->pmssLibraryFixture('IprangeInstallerFixture', 'scripts/lib/update/apps/iprange.php', <<<'PHP'
function file_exists($path) {
    $GLOBALS['result']['paths'][] = $path;
    return in_array($path, $GLOBALS['paths'], true);
}
function pmssPackageStatus($package) {
    $GLOBALS['result']['packages'][] = $package;
    return $package === $GLOBALS['missing'] ? '' : 'install ok installed';
}
function logmsg($message) { $GLOBALS['result']['logs'][] = $message; }
function pmssRunPinnedRemoteArchiveStep(...$arguments) {
    $GLOBALS['result']['builds'][] = $arguments;
    return true;
}
PHP
            .'$GLOBALS["paths"] = '.var_export($paths, true).';'
            .'$GLOBALS["missing"] = '.var_export($missing, true).';'
            .'$GLOBALS["PMSS_PACKAGES_READY"] = '.var_export($ready, true).';'
            .'$GLOBALS["result"] = ["paths" => [], "packages" => [], "logs" => [], "builds" => []];');
        return $this->pmssRunInlinePhpJson($script.'echo json_encode($GLOBALS["result"]);');
    }
}
