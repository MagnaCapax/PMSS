<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/EntrypointFixtureTestCase.php';

/** Exercise the CLI, real directory preparation and rendering with isolated I/O. */
class LighttpdConfigRefreshResultTest extends EntrypointFixtureTestCase
{
    public function testPreparationFailuresStillInstallCurrentConfigAndFailOnlyInStrictMode(): void
    {
        foreach ([[], ['--strict']] as $arguments) {
            foreach (['public-link', 'public-relative', 'dangling-public', 'lighttpd-link', 'custom-directory'] as $kind) {
                $result = $this->refreshFixture($kind, $arguments);
                $this->assertSame($arguments === [] ? 0 : 1, $result['rc'], $kind);
                $this->assertSame(['fixtur01', 'fixtur02'], $result['attempted'], 'later accounts must still run');
                $this->assertStringContainsAllStrings(['Password protected area (fixtur01)', '/user-fixtur01/'], $result['config']);
                // php.ini hardening needs only a real ~/.lighttpd; a refused www/public or custom path must not skip it.
                $this->pmssAssertArraySubsetSame(['writes' => [['root', 0644]],
                    'auxiliary' => $kind === 'lighttpd-link' ? [] : ['php.ini'],
                    'linkChanged' => false, 'elsewhere' => ['.', '..']], $result, $kind.' after refused preparation: ');
                $this->pmssAssertStringNotContainsString('lighttpd configured', $result['output']);
            }
        }
    }

    public function testCompleteAccountReportsSuccess(): void
    {
        foreach ([[], ['--strict']] as $arguments) {
            $result = $this->refreshFixture('ready', $arguments);
            $this->assertSame(0, $result['rc']);
            $this->assertStringContainsString('lighttpd configured (port=31234', $result['output']);
            $this->assertTrue(in_array('php.ini', $result['auxiliary'], true));
        }
    }

    /** A refused gate copy is retried after config/php.ini work, without republishing identical config bytes. */
    public function testFailedPanelGateCopyReportsFailureWithoutPublishingAnIdenticalConfig(): void
    {
        $rendered = $this->refreshFixture('ready')['config'];
        foreach ([[], ['--strict'], ['--strict', '--keep-identical']] as $arguments) {
            foreach (['panel-ready' => 0, 'panel-failed' => in_array('--strict', $arguments, true) ? 1 : 0] as $kind => $rc) {
                $result = $this->refreshFixture($kind, $arguments, 'missing', $rendered);
                $this->pmssAssertArraySubsetSame(['rc' => $rc, 'attempted' => ['fixtur01', 'fixtur02'], 'config' => $rendered,
                    'writes' => in_array('--keep-identical', $arguments, true) ? [] : [['root', 0644]]], $result, $kind);
                $this->assertTrue(in_array('panel-gate', $result['auxiliary'], true), 'the copy was attempted');
                $this->assertTrue(in_array('php.ini', $result['auxiliary'], true), 'php.ini still converges after a copy failure');
                $this->assertSame($kind === 'panel-ready', strpos($result['output'], 'lighttpd configured') !== false);
            }
        }
    }

    public function testConfigGenerationDeploysTheSocketGateAndFallsBackWhenDeploymentFails(): void
    {
        foreach (['socket-ready' => true, 'socket-failed' => false] as $kind => $emits) {
            $result = $this->refreshFixture($kind);
            $this->assertSame(0, $result['rc'], $result['output']);
            if ($emits) {
                $this->assertOrderedStrings(['"mod_magnet",', '"mod_auth",'], $result['config']);
                $this->assertStringContainsAllStrings(['$HTTP["url"] == "/user-fixtur01/pikkumies/ws"',
                    'auth.extern-authn = "enable"', '/.lighttpd/pikkumiesSocketGate.lua'], $result['config']);
            } else {
                $this->assertSame($this->refreshFixture('ready')['config'], $result['config']);
            }
        }
    }

    public function testWebdavReliefRetiresByNameOnlyAfterDirectoryPreparation(): void
    {
        foreach (['file', 'link', 'dangling', 'directory', 'missing'] as $relief) {
            foreach (['ready', 'public-link', 'custom-directory'] as $kind) {
                $result = $this->refreshFixture($kind, [], $relief);
                $retires = $kind === 'ready' && in_array($relief, ['file', 'link', 'dangling'], true);
                $this->assertSame($retires ? ['fixtur01'] : [], $result['retirementUsers'], $kind.' '.$relief);
                $this->assertSame(!$retires && $relief !== 'missing', $result['reliefPresent']);
                $this->assertSame($retires ? $relief : 'earlier retirement', $result['retired']);
                $this->assertSame($retires && $relief !== 'file', $result['retiredLink']);
                $this->assertSame($retires ? 'earlier retirement' : null, $result['retiredBackup']);
                $this->assertSame('unrelated fragment', $result['otherFragment']);
            }
        }
    }

    public function testConfigAndPhpIniWriteFailuresKeepLegacySuccessUnlessStrict(): void
    {
        // Before 07d20869 the CLI ignored even main-config write failures.
        foreach ([[], ['--strict']] as $arguments) {
            foreach (['config-write', 'php-write'] as $kind) {
                $result = $this->refreshFixture($kind, $arguments);
                $this->assertSame($arguments === [] ? 0 : 1, $result['rc']);
                $this->pmssAssertStringNotContainsString('lighttpd configured', $result['output']);
            }
        }
    }

    public function testIneligibleAccountSucceedsWithoutRendering(): void
    {
        foreach ([[], ['--strict']] as $arguments) {
            $result = $this->refreshFixture('ineligible', $arguments);
            $this->pmssAssertArraySubsetSame(['rc' => 0, 'config' => null, 'writes' => []], $result);
        }
    }

    public function testStrictFlagCanPrecedeOrFollowValidatedUsername(): void
    {
        foreach ([['fixtur01'], ['--strict', 'fixtur01'], ['fixtur01', '--strict']] as $arguments) {
            $result = $this->refreshFixture('public-link', $arguments);
            $this->pmssAssertArraySubsetSame(['rc' => in_array('--strict', $arguments, true) ? 1 : 0,
                'attempted' => ['fixtur01']], $result);
            $this->assertStringContainsString('Password protected area (fixtur01)', $result['config']);
        }
    }

    public function testInvalidArgumentsNeverConfigureAnAccount(): void
    {
        foreach ([['../fixtur01'], ['--strict', '../fixtur01'], ['--unknown'], ['--strict', '--unknown'], ['fixtur01', 'fixtur02']] as $arguments) {
            $result = $this->refreshFixture('ready', $arguments);
            $this->pmssAssertArraySubsetSame(['rc' => 1, 'attempted' => [], 'writes' => []], $result);
        }
    }

    /** The root watchdog never reads a link, hard link, FIFO or foreign-owned file standing in for ~/.lighttpd.conf, and never stalls on one. */
    /** The update step asks userConfigLighttpd for strict results, so a failed refresh comes back as a non-zero step and is retried. */
    public function testOnlyUpdateHttpCallerRequestsStrictRefreshResults(): void
    {
        $this->assertSame(['fixtur01', 'Configuring lighttpd vhost', "/scripts/util/userConfigLighttpd.php --strict 'fixtur01'"],
            $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('StrictRefreshFixture', 'scripts/lib/update/users/http.php',
            ' function pmssUserContextIdentity($ctx) { return [$ctx["user"], $ctx["home"]]; } '
            .'function runUserStep($user, $description, $command) { echo json_encode([$user, $description, $command]); exit(0); } ')
            .'pmssUserConfigureHttp(["user" => "fixtur01", "home" => "/fixture/fixtur01", "user_esc" => escapeshellarg("fixtur01")]);'));
    }
    public function testRootRouteConvergesReadTheHomeConfigThroughTheVerifiedReader(): void
    {
        $routes = '"^/user-fixtur01/hermes/" "^/user-fixtur01/transmission/"';
        $libraries = ['scripts/lib/user/watchdogTimeout.php', 'scripts/lib/lighttpd/watchdogConfig.php',
            'scripts/lib/lighttpd/hermesUiConverge.php', 'scripts/lib/lighttpd/transmissionProxy.php'];
        // Config rebuilds are recorded, never run. The routes in the config would call for a rebuild of both routes if the file were read.
        $script = $this->pmssLibraryFixture('LighttpdVerifiedReadFixture', $libraries, ' $GLOBALS["commands"] = [];'
            .'function pmssRuntimeDir() { return \getenv("FIXTURE_RUNTIME"); } function pmssEnvFlagEnabled($key) { return false; } function pmssLockChildClosePrefix() { return ""; }'
            .'function pmssReadRegularFileNetworkPort($path) { return null; } function readlink($path) { return false; } function is_file($path) { return false; }'
            .'function pmssCommandPipedCapture($shell, $command, $seconds, $limit, $log) { $GLOBALS["commands"][] = $command; return ["rc" => 0, "timed_out" => false]; }'
            .'function runStep($label, $command) { return 0; }'
            .'if (\getenv("FIXTURE_TRUST_READER") === "1") { function pmssReadRegularFileContentsVerified($path, ...$args) { return \basename($path) === ".lighttpd.conf" ? \getenv("FIXTURE_ROUTES") : ""; } }')
            .'pmssHermesUiConverge("fixtur01", \getenv("FIXTURE_HOME")); pmssLighttpdTransmissionRouteConverge("fixtur01", \getenv("FIXTURE_HOME")); echo \json_encode($GLOBALS["commands"]);';

        $run = function (string $home, bool $trustReader) use ($script, $routes): array {
            $result = $this->pmssExecShellCommand('timeout --kill-after=5 30 '.$this->pmssBuildInlinePhpCommand($script), ['FIXTURE_HOME' => $home, 'FIXTURE_ROUTES' => $routes,
                'FIXTURE_RUNTIME' => $this->pmssMakeTempDir('pmss-verified-read-runtime-', 0700), 'FIXTURE_TRUST_READER' => $trustReader ? '1' : '0'], '2>/dev/null');
            $this->assertSame(0, $result['rc'], 'the watchdog stalled or failed: '.$result['output']);
            return json_decode($result['output'], true) ?: [];
        };
        $fresh = function (string $kind) use ($routes): string {
            $home = $this->pmssMakeTempDir('pmss-verified-read-')."/fixtur01";
            $target = $this->pmssWriteFile($home.'/target.conf', $routes);
            $config = $home.'/.lighttpd.conf';
            if ($kind === 'symlink') {
                $this->pmssCreateSymlinkOrSkip($target, $config);
            } elseif ($kind === 'hardlink') {
                $this->assertTrue(link($target, $config));
            } elseif ($kind === 'fifo') {
                $this->assertTrue(posix_mkfifo($config, 0600));
            } else {
                $this->pmssWriteFile($config, $routes);
            }
            return $home;
        };

        // Control: when the config is read, both routes are rebuilt, so an empty record below means the file was not read.
        $this->assertSame(2, count($run($fresh('regular'), true)));
        foreach (['symlink', 'hardlink', 'fifo', 'regular'] as $kind) {
            $this->assertSame([], $run($fresh($kind), false), $kind);
        }
    }

    /** The watchdog's route retry renders with --keep-identical: an identical main config is not published again (ADR 0407). */
    public function testKeepIdenticalPublishesOnlyWhenTheMainConfigDiffers(): void
    {
        $rendered = $this->refreshFixture('ready')['config'];
        $this->assertTrue(is_string($rendered) && $rendered !== '');
        $keep = ['--keep-identical'];
        $same = $this->refreshFixture('ready', $keep, 'missing', $rendered);
        $this->pmssAssertArraySubsetSame(['rc' => 0, 'writes' => [], 'config' => $rendered], $same, 'identical config: ');
        // The rest of the refresh still runs for the account.
        $this->assertStringContainsString('lighttpd configured (port=31234', $same['output']);
        $this->assertTrue(in_array('php.ini', $same['auxiliary'], true));
        // The default invocation, which the update and addUser use, publishes it again: its restart vehicle (ADR 0314).
        $this->pmssAssertArraySubsetSame(['rc' => 0, 'writes' => [['root', 0644]]], $this->refreshFixture('ready', [], 'missing', $rendered), 'no flag: ');
        $this->pmssAssertArraySubsetSame(['rc' => 0, 'writes' => [['root', 0644]]], $this->refreshFixture('ready', ['--strict'], 'missing', $rendered), '--strict alone: ');
        // Any difference publishes: other bytes, another mode.
        foreach ([[$rendered."# drift\n", 0644], [substr($rendered, 0, -1), 0644], [$rendered, 0600], [$rendered, 0664], [$rendered, 0640]] as $index => [$seed, $mode]) {
            $result = $this->refreshFixture('ready', $keep, 'missing', $seed, $mode);
            $this->pmssAssertArraySubsetSame(['rc' => 0, 'writes' => [['root', 0644]], 'config' => $rendered], $result, 'case '.$index.': ');
        }
    }

    /** The flag may stand before or after the account; an unknown flag still refuses before any account is configured. */
    public function testKeepIdenticalFlagIsAcceptedAnywhereAndUnknownFlagsStillFail(): void
    {
        foreach ([['--keep-identical', 'fixtur01'], ['fixtur01', '--keep-identical'], ['--strict', '--keep-identical', 'fixtur01']] as $arguments) {
            $this->pmssAssertArraySubsetSame(['rc' => 0, 'attempted' => ['fixtur01']], $this->refreshFixture('ready', $arguments), implode(' ', $arguments).': ');
        }
        foreach ([['--keep-identical', '--unknown'], ['--keep-identical', 'fixtur01', 'fixtur02']] as $arguments) {
            $this->pmssAssertArraySubsetSame(['rc' => 1, 'attempted' => [], 'writes' => []], $this->refreshFixture('ready', $arguments), implode(' ', $arguments).': ');
        }
    }

    /** $seed is written as ~/.lighttpd.conf (mode $seedMode) before the run, to stand for the file an earlier render published. */
    private function refreshFixture(string $kind, array $arguments = [], string $relief = 'missing', ?string $seed = null, int $seedMode = 0644): array
    {
        $home = $this->pmssMakeTempDir('pmss-lighttpd-refresh-');
        mkdir($home.'/www', 0755);
        mkdir($home.'/elsewhere', 0700);
        $this->pmssWriteFile($home.'/.rtorrent.rc', 'fixture');
        if ($seed !== null) {
            $this->pmssWriteFile($home.'/.lighttpd.conf', $seed);
            chmod($home.'/.lighttpd.conf', $seedMode);
        }
        if ($kind === 'socket-ready' || $kind === 'socket-failed') {
            $this->pmssWriteFile($home.'/mod_magnet.so', 'fixture module');
            $this->pmssEnsureDir($home.'/.lighttpd');
            if ($kind === 'socket-failed') symlink($home.'/mod_magnet.so', $home.'/.lighttpd/pikkumiesSocketGate.lua');
        }
        if (in_array($kind, ['public-link', 'public-relative', 'dangling-public', 'lighttpd-link'], true)) {
            // public-relative is the customer-made shape seen live: www/public -> ../public (a real directory).
            symlink($kind === 'dangling-public' ? $home.'/missing' : ($kind === 'public-relative' ? '../elsewhere' : $home.'/elsewhere'),
                $home.($kind === 'lighttpd-link' ? '/.lighttpd' : '/www/public'));
        } elseif ($kind === 'custom-directory') {
            mkdir($home.'/.lighttpd/custom', 0755, true);
        }
        // Refused directory preparation must leave even a known legacy fragment untouched.
        if ($kind !== 'lighttpd-link') {
            $custom = $home.'/.lighttpd/custom.d';
            $this->pmssEnsureDir($custom);
            $this->pmssWriteFile($custom.'/other.conf', 'unrelated fragment');
            $this->pmssWriteFile($home.'/.lighttpd/pmss-webdav-public-relief.conf.retired', 'earlier retirement');
            $path = $custom.'/pmss-webdav-public-relief.conf';
            if ($relief === 'file') $this->pmssWriteFile($path, $relief);
            if ($relief === 'directory') mkdir($path);
            if ($relief === 'link' || $relief === 'dangling') {
                if ($relief === 'link') $this->pmssWriteFile($home.'/relief-target', $relief);
                symlink($home.'/relief-target', $path);
            }
        }
        $script = <<<'PHP'
class UserConfigStore { public function get($user) { return []; } }
function pmssValidateUsername($user) { return $user === 'fixtur01' || $user === 'fixtur02'; }
function pmssShouldConfigureLighttpdForHome($home) { return $GLOBALS['kind'] !== 'ineligible'; }
function pmssPrepareLighttpdUserDirectories($user, $home, $deflate, &$reason) {
    $GLOBALS['attempted'][] = $user;
    // The second account succeeds without overwriting the first account's result.
    if ($user === 'fixtur02') return true;
    return \pmssPrepareLighttpdUserDirectories($user, $GLOBALS['home'], $deflate, $reason);
}
function pmssLighttpdAccountDirReady($home) {
    return $home === '/home/fixtur02' ? true : \pmssLighttpdAccountDirReady($GLOBALS['home']);
}
function pmssReadRegularFileInt($path) { return 31234; }
function pmssLighttpdProxyPortsEnsure($paths) { return ['rclone' => 31235, 'qbittorrent' => 31236]; }
function pmssLighttpdDockerClientPort($user, $app) { return null; }
function pmssReadUserSlicePropertiesByUsername($user, $keys) { return []; }
function pmssLighttpdResourcePlan($props, $defaults, $config) {
    return ['memoryLimit' => 256, 'maxProcs' => 1, 'children' => 6, 'cpuQuotaPercent' => 100];
}
function pmssUserPanelSessionLoginEnabledFromPayload($config) { return strpos($GLOBALS['kind'], 'panel-') === 0; }
function pmssLighttpdPanelSessionGateDeploy($user, $home) {
    if ($user === 'fixtur02') return true;
    $GLOBALS['auxiliary'][] = 'panel-gate';
    return $GLOBALS['kind'] !== 'panel-failed';
}
function pmssLighttpdPanelSessionLoginOptions(...$args) { return []; }
function pmssLighttpdPikkumiesSocketPrepare($user, $home, $ready) {
    // Keep the new dependency inside the private home; other cases model an unavailable module.
    if ($user !== 'fixtur01' || !in_array($GLOBALS['kind'], ['socket-ready', 'socket-failed'], true)) return [];
    return \pmssLighttpdPikkumiesSocketPrepare($user, $GLOBALS['home'], $ready, [$GLOBALS['home'].'/mod_magnet.so']);
}
function pmssWriteUserFile($path, $content, $owner, $mode) {
    if (strpos($path, '/fixtur02/') !== false) return true;
    $GLOBALS['writes'][] = [$owner, $mode];
    if ($GLOBALS['kind'] === 'config-write') return false;
    return \file_put_contents($GLOBALS['home'].'/.lighttpd.conf', $content) === strlen($content);
}
// The suite runs unprivileged, so a root-owned file cannot exist here: read the fixture file as its own owner and report
// group 0. The real owner, group, mode and link checks are run on real files in LighttpdKeepIdenticalConfigTest.
function pmssReadRegularFileContentsVerified($path, $uid = null, $max = 4096, &$meta = null) {
    $held = \pmssReadRegularFileContentsVerified(\str_replace('/home/fixtur01', $GLOBALS['home'], $path), $uid === 0 ? \posix_getuid() : $uid, $max, $meta);
    if (\is_array($meta)) $meta['gid'] = 0;
    return $held;
}
function pmssEnsureWebdavLockDatabase($user, $home) { if ($user === 'fixtur01') $GLOBALS['auxiliary'][] = 'webdav'; }
function pmssMediaStackPortsEnsure($user, $home) { if ($user === 'fixtur01') $GLOBALS['auxiliary'][] = 'media-ports'; return []; }
function pmssLighttpdWriteManagedProxyFragment($app, $user, ...$args) { if ($user === 'fixtur01') $GLOBALS['auxiliary'][] = 'proxy'; }
function pmssLighttpdDelugeWebPortResolve(...$args) { return null; }
function pmssLighttpdSyncPhpIni($path, $user, $memory, &$reason) {
    if ($user === 'fixtur02') return true;
    $GLOBALS['auxiliary'][] = 'php.ini';
    return $GLOBALS['kind'] !== 'php-write';
}
function file_exists($path) {
    return strpos($path, '/etc/seedbox/runtime/ports') === 0 || $path === '/root/backups' || \file_exists($path);
}
function is_dir($path) { return $path === '/etc/seedbox/runtime/ports' ? false : \is_dir($path); }
function is_readable($path) { return false; }
function file_get_contents($path) { return \file_get_contents($GLOBALS['template']); }
function glob($pattern) { return []; }
function exec(...$args) { throw new \RuntimeException('Unexpected external command'); }
function is_file($path) { return \is_file(str_replace('/home/fixtur01', $GLOBALS['home'], $path)); }
function is_link($path) { return \is_link(str_replace('/home/fixtur01', $GLOBALS['home'], $path)); }
function clearstatcache($realpath = false, $path = '') {
    \clearstatcache($realpath, str_replace('/home/fixtur01', $GLOBALS['home'], $path));
}
function pmssBuildUserShellCommand($user, $command) {
    if ($user !== 'fixtur01') throw new \RuntimeException('Unexpected retirement account');
    $GLOBALS['retirementUsers'][] = $user;
    return str_replace('/home/fixtur01', $GLOBALS['home'], $command);
}
function runStep($label, $command) {
    \exec($command, $output, $rc); return $rc;
}
function pmssDetectDistro() { return ['version' => 11]; }
function pmssManagedUsersSelectFromCommand($command, $user, $options) {
    return \pmssManagedUsersSelectFromList(['fixtur01', 'fixtur02'], $user, $options);
}
function pmssRunCliEntrypointWithArgv(...$args) {}
PHP;
        $script .= '$GLOBALS["home"] = '.var_export($home, true).';';
        $script .= '$GLOBALS["kind"] = '.var_export($kind, true).';';
        $script .= '$GLOBALS["relief"] = '.var_export($relief, true).';';
        $script .= '$GLOBALS["arguments"] = '.var_export($arguments, true).';';
        $script .= '$GLOBALS["template"] = '.var_export($this->pmssRepoPath('etc/seedbox/config/template.lighttpd'), true).';';
        $script = $this->pmssLibraryFixture('LighttpdRefreshFixture', 'scripts/lib/lighttpd/userConfigApply.php', $script);
        $path = $this->pmssRepoPath('scripts/util/userConfigLighttpd.php');
        $source = $this->pmssEntrypointFileSource('scripts/util/userConfigLighttpd.php', ['__DIR__' => var_export(dirname($path), true), '__FILE__' => var_export($path, true)]);
        $script .= 'eval('.var_export('namespace LighttpdRefreshFixture;'.$source, true).');';
        $script .= 'require_once '.var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';';
        $script .= <<<'PHP'
$GLOBALS['attempted'] = $GLOBALS['writes'] = $GLOBALS['auxiliary'] = $GLOBALS['retirementUsers'] = [];
\define('PMSS_TEST_MODE', true);
\putenv('PMSS_TEST_MODE=1');
[$rc, $output] = \pmssTestingStdoutCapture(__NAMESPACE__.'\\pmssUserConfigLighttpdMain', [array_merge(['userConfigLighttpd.php'], $GLOBALS['arguments'])]);
// Reapplying a successfully retired fragment must not touch the retained backup again.
if ($GLOBALS['kind'] === 'ready' && in_array($GLOBALS['relief'], ['file', 'link', 'dangling'], true)) {
    \pmssTestingStdoutCapture(__NAMESPACE__.'\\pmssUserConfigLighttpdMain', [['userConfigLighttpd.php', 'fixtur01']]);
}
$reliefPath = $GLOBALS['home'].'/.lighttpd/custom.d/pmss-webdav-public-relief.conf';
$retiredPath = $GLOBALS['home'].'/.lighttpd/pmss-webdav-public-relief.conf.retired';
$retired = \is_link($retiredPath) ? (\file_exists($retiredPath) ? \file_get_contents($retiredPath) : 'dangling')
    : (\is_file($retiredPath) ? \file_get_contents($retiredPath) : null);
// Ignore the successful second account's auxiliary activity and success line.
echo json_encode(['rc' => $rc, 'attempted' => $GLOBALS['attempted'], 'writes' => $GLOBALS['writes'],
    'config' => \is_file($GLOBALS['home'].'/.lighttpd.conf') ? \file_get_contents($GLOBALS['home'].'/.lighttpd.conf') : null,
    'auxiliary' => $GLOBALS['auxiliary'], 'output' => preg_replace('/^\[user:fixtur02\].*\n/m', '', $output),
    'linkChanged' => in_array($GLOBALS['kind'], ['public-link', 'public-relative', 'dangling-public', 'lighttpd-link'], true)
        && !\is_link($GLOBALS['home'].($GLOBALS['kind'] === 'lighttpd-link' ? '/.lighttpd' : '/www/public')),
    'elsewhere' => \scandir($GLOBALS['home'].'/elsewhere'),
    'retirementUsers' => $GLOBALS['retirementUsers'], 'reliefPresent' => \file_exists($reliefPath) || \is_link($reliefPath),
    'retired' => $retired, 'retiredLink' => \is_link($retiredPath),
    'retiredBackup' => \is_file($retiredPath.'.~1~') ? \file_get_contents($retiredPath.'.~1~') : null,
    'otherFragment' => \is_file($GLOBALS['home'].'/.lighttpd/custom.d/other.conf')
        ? \file_get_contents($GLOBALS['home'].'/.lighttpd/custom.d/other.conf') : null]);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }
}
