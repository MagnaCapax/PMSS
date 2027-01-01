<?php
/** Verify package-install deadline policy, pinned deb scoping and generated apt configuration. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';

class PackageInstallDeadlineTest extends LibraryFixtureTestCase
{
    public function testPackageDeadlineFloorPreservesHigherOverridesAndTheSharedReader(): void
    {
        // The shared reader still accepts small values and zero; only install callers add the floor.
        $expected = [];
        $script = 'require_once '.var_export(dirname(__DIR__, 2).'/runtime.php', true).'; $rows = [];';
        foreach ([[null, 1200, 7200], ['', 1200, 7200], ['900', 900, 7200], ['14400', 14400, 14400],
            ['0', 0, 7200], ['7200', 7200, 7200], ['invalid', 1200, 7200]] as [$timeout, $shared, $install]) {
            $script .= 'putenv('.var_export($timeout === null ? 'PMSS_COMMAND_TIMEOUT' : 'PMSS_COMMAND_TIMEOUT='.$timeout, true).');'
                .'$rows[] = [pmssCommandTimeoutSeconds("apt-get update"), pmssPackageInstallTimeoutSeconds(), getenv("PMSS_COMMAND_TIMEOUT")];';
            $expected[] = [$shared, $install, $timeout ?? false];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script.'echo json_encode($rows);'));
    }

    public function testPinnedDebInstallScopesTheDeadlineAndPreservesResults(): void
    {
        // An ordinary failure or timeout remains a failed install after the scope is restored.
        foreach ([null, '', '0', '900', '14400'] as $timeout) foreach ([0, 100, 124] as $rc) {
            $result = $this->pinnedFixture($timeout, $rc);
            $this->assertSame($rc === 0, $result['ok']);
            $this->assertSame($timeout ?? false, $result['after']);
            $this->assertSame([['Installing fixture package', "dpkg -i '/fixture/package.deb'",
                $timeout === '14400' ? '14400' : '7200']], $result['steps']);
        }
    }

    public function testPinnedDebInstallRestoresTheOverrideAfterThrowables(): void
    {
        // Exceptions and engine errors must preserve both identity and the exact prior override.
        foreach ([null, '', '0', '900', '14400'] as $timeout) foreach (['RuntimeException', 'Error'] as $class) {
            $result = $this->pinnedFixture($timeout, 0, $class);
            $this->assertTrue($result['sameFailure']);
            $this->assertSame($timeout ?? false, $result['after']);
            $this->assertSame($timeout === '14400' ? '14400' : '7200', $result['steps'][0][2]);
        }
    }

    public function testPinnedDebDryRunStillSkipsInstallation(): void
    {
        // Dry runs must not enter the install scope or invoke dpkg.
        $result = $this->pinnedFixture('900', 100, null, true);
        $this->assertTrue($result['ok']);
        $this->assertSame([], $result['steps']);
        $this->assertSame('900', $result['after']);
    }

    public function testGeneratedAptConfigurationKeepsDpkgInTheDeadlineProcessGroup(): void
    {
        // Capture the generated configuration and its idempotent second pass without host writes.
        $script = $this->pmssLibraryFixture('PackageAptConfigurationFixture', 'scripts/lib/update/environment.php', <<<'PHP'
$GLOBALS['contents'] = false; $GLOBALS['writes'] = []; $GLOBALS['modes'] = [];
function file_get_contents($path) { return $GLOBALS['contents']; }
function pmssWriteManagedPathFile($path, $contents, $description, $logger) {
    $GLOBALS['writes'][] = [$path, $contents]; $GLOBALS['contents'] = $contents; return true;
}
function chmod($path, $mode) { $GLOBALS['modes'][] = [$path, $mode]; return true; }
PHP
        );
        $result = $this->pmssRunInlinePhpJson($script.<<<'PHP'
$logger = static function ($message) {};
pmssConfigureAptNonInteractive($logger); pmssConfigureAptNonInteractive($logger);
echo json_encode(['writes' => $GLOBALS['writes'], 'modes' => $GLOBALS['modes']]);
PHP
        );
        $this->assertSame(1, count($result['writes']), 'An unchanged configuration must not be rewritten');
        $path = '/etc/apt/apt.conf.d/90pmss-noninteractive';
        $this->assertSame($path, $result['writes'][0][0]);
        $this->assertStringContainsString('DPkg::Use-Pty "0";', $result['writes'][0][1]);
        $this->assertSame([[$path, 0644]], $result['modes']);
    }

    /** Run only the real pinned-deb callback; artifact acquisition and package commands are inert. */
    private function pinnedFixture(?string $timeout, int $rc, ?string $throw = null, bool $dry = false): array
    {
        $setup = '$GLOBALS["options"] = '.var_export(['rc' => $rc, 'throw' => $throw, 'dry' => $dry], true).';'
            .'putenv('.var_export($timeout === null ? 'PMSS_COMMAND_TIMEOUT' : 'PMSS_COMMAND_TIMEOUT='.$timeout, true).');'
            .<<<'PHP'
$GLOBALS['steps'] = []; $class = $GLOBALS['options']['throw'];
$GLOBALS['failure'] = $class === null ? null : new $class('package install fault');
function pmssPinnedRemoteArtifactTempFileUse($label, $url, $hash, $callback, ...$options) {
    return $callback('/fixture/package.deb');
}
function pmssEnvFlagEnabled($key) { return $GLOBALS['options']['dry']; }
function dpkgCmd($args) { return 'dpkg '.$args; }
function runStep($description, $command) {
    $GLOBALS['steps'][] = [$description, $command, getenv('PMSS_COMMAND_TIMEOUT')];
    if ($GLOBALS['failure'] !== null) throw $GLOBALS['failure'];
    return $GLOBALS['options']['rc'];
}
PHP;
        $script = $this->pmssLibraryFixture('PinnedDebDeadlineFixture', 'scripts/lib/update/apps/remoteBinary.php', $setup);
        return $this->pmssRunInlinePhpJson($script.<<<'PHP'
$ok = null; $sameFailure = null;
try { $ok = pmssInstallPinnedRemoteDebPackage('fixture package', 'https://example.invalid/package.deb', str_repeat('a', 64)); }
catch (\Throwable $error) { if ($error !== $GLOBALS['failure']) throw $error; $sameFailure = true; }
echo json_encode(['ok' => $ok, 'steps' => $GLOBALS['steps'], 'after' => getenv('PMSS_COMMAND_TIMEOUT'), 'sameFailure' => $sameFailure]);
PHP
        );
    }
}
