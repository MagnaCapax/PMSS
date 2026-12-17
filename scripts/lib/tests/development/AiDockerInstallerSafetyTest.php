<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../update/rootOwnedTree.php';

class AiDockerInstallerSafetyTest extends TestCase
{
    /** Run the Node.js runtime resolver with every effect recorded; a tree that is not root-owned is refreshed first. */
    private function runNodeRuntimeResolve(bool $needsRefresh): array
    {
        $source = substr($this->pmssReadRepoFile('scripts/lib/update/apps/aiTools/node.php'), strlen('<?php'));
        $script = 'namespace AiNodeFixture; $GLOBALS["ev"] = []; $GLOBALS["extracted"] = false;'
            .'function is_dir($p) { return true; } function is_executable($p) { return $GLOBALS["extracted"]; }'
            .'function pmssDirectoryEntriesRead($p) { return ["node-v20.1-linux-x64", ".pmss-remove-0123456789abcdef", "node-v22.23.4-linux-x64"]; }'
            .'function pmssRootOwnedTreeNeedsRefresh($p) { $GLOBALS["ev"][] = ["refresh", $p]; return '.var_export($needsRefresh, true).'; }'
            .'function pmssRootOwnedTreeRemove($p) { $GLOBALS["ev"][] = ["remove", $p]; return true; }'
            .'function pmssCommandPath($n) { return ""; }'
            .'function pmssBuildCommand($b, array $a) { return $b." ".implode(" ", array_map("escapeshellarg", $a)); }'
            .'function runStep($label, $command) { $GLOBALS["ev"][] = ["step", $label, $command]; $GLOBALS["extracted"] = $GLOBALS["extracted"] || strpos($label, "Extracting") === 0; return 0; }'
            .'function pmssPinnedRemoteArtifactTempFileUse($label, $url, $hash, $use) { $GLOBALS["ev"][] = ["download", $url]; return $use("/fixture/node.tar.xz"); }'
            .'eval('.var_export('namespace AiNodeFixture;'.$source, true).');'
            .'$logger = function ($m) { $GLOBALS["ev"][] = ["log", $m]; };'
            .'$binary = pmssAiToolsNodeRuntimeResolve(false, true, $logger);'
            .'echo json_encode([$binary, $GLOBALS["ev"]]);';
        return $this->pmssRunInlinePhpJson($script);
    }

    /** The shared Node.js runtime is replaced when any part of it is not owned by root, and is unpacked as root with no archive owner or mode kept. */
    public function testAiToolsArchiveExtractionAndNodeRefreshOrder(): void
    {
        $root = '/opt/pmss/ai-tools';
        $node = $root.'/node-v22.23.4-linux-x64';
        [$binary, $events] = $this->runNodeRuntimeResolve(true);
        $this->assertSame($node.'/bin/node', $binary);
        $kinds = array_map(static function (array $event): string { return $event[0] === 'step' ? $event[1] : $event[0].' '.($event[1] ?? ''); }, $events);
        // Obsolete and staged trees go first, the current tree is refreshed before anything is downloaded and unpacked.
        $this->assertSame([
            'log [INFO] Removing unused AI tools Node.js runtime: '.$root.'/node-v20.1-linux-x64', 'remove '.$root.'/node-v20.1-linux-x64',
            'log [INFO] Removing staged AI tools Node.js runtime: '.$root.'/.pmss-remove-0123456789abcdef', 'remove '.$root.'/.pmss-remove-0123456789abcdef',
            'refresh '.$node, 'log [INFO] Refreshing AI tools Node.js runtime with non-root-owned entries: '.$node, 'remove '.$node,
            'Ensuring AI tools install root exists', 'download https://nodejs.org/dist/v22.23.4/node-v22.23.4-linux-x64.tar.xz',
            'Extracting pinned Node.js runtime for AI CLI tools',
        ], $kinds);
        $extract = end($events)[2];
        $this->assertSame("umask 022 && tar '--no-same-owner' '--no-same-permissions' '-xJf' '/fixture/node.tar.xz' '-C' '".$root."'", $extract);
        // A tree that is already root-owned is not removed.
        [, $kept] = $this->runNodeRuntimeResolve(false);
        $this->assertTrue(in_array(['refresh', $node], $kept, true));
        $this->assertFalse(in_array(['remove', $node], $kept, true));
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
