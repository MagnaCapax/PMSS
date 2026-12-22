<?php
/** Run the Debian 10 Deluge 2.0.5 source build with host effects recorded; lock where it unpacks and compiles. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class DelugeInstallerFlowCharacterizationTest extends TestCase
{
    /** Inline deluge.php with every host effect replaced by a recorder (state: debian, version, archiveFailure). */
    private function fixture(array $state = []): array
    {
        $source = preg_replace('/^require_once .*;$/m', '', $this->pmssReadRepoFile('scripts/lib/update/apps/deluge.php'));
        return $this->pmssRunInlinePhpJson('namespace DelugeInstallerFixture;require_once '.var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';'.<<<'PHP'
function event($kind, ...$args) { $GLOBALS['events'][] = array_merge([$kind], $args); }
function pmssEnvFlagEnabled($key) { return false; }
function pmssAppVersionProbeMatch($commands, $pattern, $capture = 0) { event('probe', $commands[0]); return $GLOBALS['state']['version'] ?? null; }
function file_get_contents($path) { event('read', $path); return $GLOBALS['state']['debian'] ?? '10.13'; }
function pmssBuildCommand($binary, $arguments) { return json_encode([$binary, $arguments]); }
function runStep($label, $command) { event('step', $label, $command); return 0; }
function pmssRunPinnedRemoteArchiveStep(...$args) { event('archive', ...$args); return ($GLOBALS['state']['archiveFailure'] ?? false) !== true; }
function pmssDelugePatchAll($dryRun, $log) { event('patch', $dryRun); }
PHP
            .'$GLOBALS["state"] = '.var_export($state, true).'; $GLOBALS["events"] = [];'
            // Model the include's implicit EOF result as well as the explicit refusal return.
            .'[[$returned, $error], $output] = \\pmssTestingStdoutCapture("pmssTestingOperationSnapshot", [static function () { return eval('.var_export('namespace DelugeInstallerFixture;'.substr($source, 5)."\nreturn 1;", true).'); }]);'
            .'echo json_encode(["events" => $GLOBALS["events"], "output" => $output, "error" => $error, "returned" => $returned]);');
    }

    private function events(array $result, string $kind): array
    {
        return array_values(array_filter($result['events'], static function (array $event) use ($kind): bool {
            return $event[0] === $kind;
        }));
    }

    public function testDebianTenBuildUnpacksAndCompilesInTheRootCompileWorkspace(): void
    {
        $result = $this->fixture();
        $this->pmssAssertArraySubsetSame(['error' => null, 'returned' => 1,
            'output' => "#### Deluge install // update\n\t*** Deluge pip install (target 2.0.5)\n"], $result);
        $this->assertSame(['read', 'probe', 'step', 'archive', 'step', 'patch'], array_column($result['events'], 0));
        // The archive helper gets no work directory, so it unpacks in its own default workspace.
        $args = array_slice($this->events($result, 'archive')[0], 1);
        $this->assertSame(7, count($args), 'the archive helper call names a work directory');
        $this->assertSame(['Deluge 2.0.5 source tarball', 'deluge-2.0.5.tar.xz', 'deluge-2.0.5', 'Extracting Deluge source', []],
            [$args[0], $args[3], $args[4], $args[5], $args[6]]);
        $steps = $this->events($result, 'step');
        $this->assertSame(['Installing Deluge pip dependencies (no global upgrades)', 'Building Deluge from source'], array_column($steps, 1));
        $this->assertSame('cd /root/compile/deluge-2.0.5; python3 setup.py build; python setup.py install', $steps[1][2]);
        $this->assertSame([['patch', false]], $this->events($result, 'patch'));
    }

    public function testRefusedArchiveStopsBeforeBuildAndPatching(): void
    {
        $result = $this->fixture(['archiveFailure' => true]);
        $this->pmssAssertArraySubsetSame(['error' => null, 'returned' => null], $result);
        $this->assertSame(['Installing Deluge pip dependencies (no global upgrades)'], array_column($this->events($result, 'step'), 1));
        $this->assertSame(1, count($this->events($result, 'archive')));
        $this->assertSame([], $this->events($result, 'patch'));
    }

    public function testInstalledTargetVersionSkipsUnpackAndBuild(): void
    {
        $result = $this->fixture(['version' => '2.0.5']);
        $this->pmssAssertArraySubsetSame(['error' => null, 'returned' => 1,
            'output' => "#### Deluge install // update\n\t*** Deluge already at target version (2.0.5); skipping pip build\n"], $result);
        foreach (['archive', 'step'] as $kind) $this->assertSame([], $this->events($result, $kind), $kind);
        $this->assertSame([['patch', false]], $this->events($result, 'patch'));
    }
}
