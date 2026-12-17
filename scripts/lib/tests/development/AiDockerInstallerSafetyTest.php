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

    /** Run the docker installer entrypoint on a fake Debian release and uname, recording what it installs. */
    private function runDockerEntrypoint(string $uname, int $debian): array
    {
        $source = $this->pmssReadRepoFile('scripts/lib/update/apps/docker.php');
        $source = str_replace('__DIR__', var_export($this->pmssRepoPath('scripts/lib/update/apps'), true), substr($source, strpos($source, '<?php') + 5));
        $script = 'namespace DockerSlirpFixture; $GLOBALS["uname"] = '.var_export($uname, true).'; $GLOBALS["debian"] = '.$debian.'; $GLOBALS["calls"] = [];'
            .'function runStep(...$args) {} function logmsg($message) { $GLOBALS["calls"][] = ["log", $message]; }'
            .'function shell_exec($command) { return $GLOBALS["uname"]; } function pmssDistroVersionFromEnv() { return $GLOBALS["debian"]; }'
            .'function pmssInstallPinnedRemoteBinary(...$args) { $GLOBALS["calls"][] = ["install", $args]; return true; }'
            .'eval('.var_export('namespace DockerSlirpFixture;'.$source, true).'); echo "\\n@@J@@".json_encode([$GLOBALS["calls"], PMSS_DOCKER_SLIRP_SHA256]);';
        $out = explode('@@J@@', $this->pmssRunInlinePhp($script, ['PMSS_DRY_RUN' => '1', 'PMSS_DOCKER_NO_ENTRYPOINT' => '0']));
        return $this->pmssDecodeJsonArray((string) end($out));
    }

    public function testDockerSlirpInstallIsPinnedUnderItsOwnName(): void
    {
        $installs = function (string $uname, int $debian): array {
            [$calls, $pins] = $this->runDockerEntrypoint($uname, $debian);
            return [array_values(array_filter($calls, static function (array $call): bool { return $call[0] === 'install'; })), $pins, $calls];
        };
        [$installed, $pins] = $installs("x86_64\n", 11);
        foreach ($pins as $arch => $sha256) $this->assertMatches('/\A[a-f0-9]{64}\z/D', $sha256, 'pin of '.$arch);
        $this->assertSame(1, count($installed));
        [, $url, $sha256, $destination, $force] = $installed[0][1];
        $this->assertSame($pins['x86_64'], $sha256, 'the download is verified against the pin of its own architecture');
        $this->assertMatches('~^https://github\.com/rootless-containers/slirp4netns/releases/download/v[0-9.]+/slirp4netns-x86_64$~', $url);
        $this->assertSame('/usr/local/bin/slirp4netns', $destination, 'the helper is found under its own name on PATH');
        $this->assertTrue($force === true);
        [$arm] = $installs('aarch64', 11);
        $this->assertSame($pins['aarch64'], $arm[0][1][2]);
        $this->assertStringContainsString('slirp4netns-aarch64', $arm[0][1][1]);
        // An architecture without a pin installs nothing; an unsafe uname falls back to the x86_64 pin.
        [$none, , $calls] = $installs('mips', 11);
        $this->assertSame([], $none);
        $this->assertTrue(in_array(['log', '[docker] Warning: no pinned slirp4netns build for mips; skipping helper install.'], $calls, true));
        $this->assertSame($pins['x86_64'], $installs('-evil', 11)[0][0][1][2]);
        // Debian 12 and later carry their own helper: nothing is downloaded.
        $this->assertSame([], $installs('x86_64', 12)[0]);
    }
}
