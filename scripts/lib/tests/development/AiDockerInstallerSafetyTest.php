<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../update/rootOwnedTree.php';

class AiDockerInstallerSafetyTest extends TestCase
{
    public function testAiToolsArchiveExtractionAndNodeRefreshOrder(): void
    {
        $this->pmssAssertRepoFileContainsString('scripts/lib/update/apps/aiToolsInstall.php', "require_once __DIR__.'/../rootOwnedTree.php';");
        $this->pmssAssertRepoFileContainsOrderedStrings('scripts/lib/update/apps/aiTools/node.php', [
            'if (!$dryRun && is_dir($installRoot))',
            "preg_match('/\\A\\.pmss-remove-[0-9a-f]{16}\\z/', \$entry)",
            "preg_match('/\\Anode-v[0-9]+(?:\\.[0-9]+)*-linux-x64\\z/', \$entry)",
            'pmssRootOwnedTreeRemove($oldDir)',
            'pmssRootOwnedTreeNeedsRefresh($nodeDir)',
            'pmssRootOwnedTreeRemove($nodeDir)',
            'is_executable($nodeBinary)',
            "runStep('Extracting pinned Node.js runtime for AI CLI tools', 'umask 022 && '.pmssBuildCommand('tar', ['--no-same-owner', '--no-same-permissions'",
        ]);
        $this->pmssAssertRepoFileContainsString('scripts/lib/update/apps/aiTools/codexInstall.php',
            "runStep('Extracting Codex CLI archive', 'umask 022 && '.pmssBuildCommand('tar', ['--no-same-owner', '--no-same-permissions'");
        $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/update/apps/aiTools/node.php', [
            "preg_match('/\\Anode-v[0-9]+(?:\\.[0-9]+)*-linux-x64\\z/', \$entry)",
            'pmssRootOwnedTreeRemove($oldDir)',
        ]);
        $this->pmssAssertRepoFileContainsString('scripts/lib/update/apps/arr/activation.php',
            'umask 022 && tar --no-same-owner --no-same-permissions -xzf %s -C %s');
    }

    public function testAiToolsNodeTreeOwnershipAndLinkSafeRemoval(): void
    {
        $root = $this->pmssMakeTempDir('pmss-ai-node-');
        $tree = $root.'/node-v22.23.4-linux-x64';
        $outside = $root.'/outside';
        $this->assertSame(1, @file_put_contents($this->pmssEnsureDir($tree.'/bin', 0700).'/node', 'n'));
        $this->assertSame(1, @file_put_contents($this->pmssEnsureDir($outside, 0777).'/keep', 'x'));
        $this->assertTrue(@symlink($outside, $tree.'/bin/outside-link'));

        $uid = @fileowner($tree);
        $this->assertTrue(is_int($uid));
        $this->assertFalse(\pmssRootOwnedTreeNeedsRefresh($tree, $uid));
        $this->assertTrue(\pmssRootOwnedTreeNeedsRefresh($tree, $uid + 1));
        $this->assertTrue(\pmssRootOwnedTreeNeedsRefresh($tree.'/bin/outside-link', $uid));
        $this->assertTrue(\pmssRootOwnedTreeRemove($tree));
        $this->assertFalse(file_exists($tree));
        $this->assertSame([], glob($root.'/.pmss-remove-*'));
        $this->assertTrue(is_file($outside.'/keep'));
        $this->assertTrue(\pmssRootOwnedTreeRemove($tree));

        $stale = $root.'/.pmss-remove-0123456789abcdef';
        $this->assertSame(1, @file_put_contents($this->pmssEnsureDir($stale.'/tree/bin', 0700).'/node', 'n'));
        $this->assertTrue(\pmssRootOwnedTreeRemove($stale));
        $this->assertSame([], glob($root.'/.pmss-remove-*'));
    }

    public function testCodexFallbackConfigWriteIsChecked(): void
    {
        $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/update/apps/aiTools/codexInstall.php', [
            'function pmssAiToolsCodexFallbackConfigEnsure(bool $dryRun, ?callable $logger = null): void',
            "pmssPathExistsOrLink(\$path)",
            'Refusing to write Codex fallback config: unsafe target exists.',
            '@file_put_contents($path, $content) === false',
            'Unable to write Codex fallback config.',
            '!@chmod($path, 0644)',
            'Unable to set Codex fallback config mode.',
            'pmssAiToolsCodexFallbackConfigEnsure($dryRun);',
        ]);
    }

    /** The architecture becomes part of a download address: anything but a plain name falls back to x86_64. */
    public function testDockerSlirpArchitectureIsValidatedBeforeUrlUse(): void
    {
        // input, resulting architecture, warning logged
        $cases = [["x86_64\n", 'x86_64', false], ['aarch64', 'aarch64', false], ['armv7l', 'armv7l', false],
            [null, 'x86_64', false], ['', 'x86_64', false], ['-evil', 'x86_64', true], ['../x', 'x86_64', true],
            ['a b', 'x86_64', true], ["aarch64\nx", 'x86_64', true], ['x?y=1', 'x86_64', true], ['$(id)', 'x86_64', true]];
        $results = $this->pmssRunRepoInlinePhpRequireJson('scripts/lib/update/apps/docker.php',
            'echo json_encode(array_map(function ($in) { $log = []; $arch = pmssDockerSlirpArchitectureFromOutput($in, function ($m) use (&$log) { $log[] = $m; });'
            .' return [$in, $arch, $log !== []]; }, json_decode(getenv("CASES"), true)));',
            ['PMSS_DOCKER_NO_ENTRYPOINT' => '1', 'CASES' => json_encode(array_column($cases, 0))]);
        $this->assertSame($cases, $results);
    }

    public function testDockerSlirpInstallIsPinnedUnderItsOwnName(): void
    {
        $this->pmssAssertRepoFileContainsOrderedStrings('scripts/lib/update/apps/docker.php', [
            "require_once __DIR__.'/remoteBinary.php';",
            'const PMSS_DOCKER_SLIRP_SHA256 = [',
            '$slirpSha256 = PMSS_DOCKER_SLIRP_SHA256[$arch] ?? \'\';',
            'no pinned slirp4netns build for',
            "'https://github.com/rootless-containers/slirp4netns/releases/download/v1.3.6/slirp4netns-'.\$arch",
            "pmssInstallPinnedRemoteBinary('slirp4netns v1.3.6', \$slirpUrl, \$slirpSha256, '/usr/local/bin/slirp4netns', true);",
            "pmssDockerSlirpHelperMatchesPin('/usr/local/bin/slirp4netns', \$slirpSha256)",
            "pmssDockerRemoveStraySlirpCopies('/usr/local/bin', \$dryRun);",
            "runStep('[docker] Docker: creating iptables symlink'",
            "} elseif (\$version >= 12) {\n    pmssDockerRemoveStraySlirpCopies('/usr/local/bin', \$dryRun);",
        ]);
        $source = $this->pmssReadRepoFile('scripts/lib/update/apps/docker.php');
        $this->assertStringContainsAndOmitsStrings([], ["'/usr/local/bin/']", '@tempnam(', 'download/v1.3.2/', '--version'],
            $source, 'docker.php must not contain ');
        foreach (['x86_64', 'aarch64', 'armv7l', 'ppc64le', 'riscv64', 's390x'] as $arch) {
            $this->assertMatches("/'".$arch."' => '[a-f0-9]{64}',/", $source, $arch);
        }
    }
}
