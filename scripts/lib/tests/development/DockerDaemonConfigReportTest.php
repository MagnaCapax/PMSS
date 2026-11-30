<?php
/** Hermetic Docker daemon-age, ownership and report integration fixtures. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/agentDiagnostics/dockerDaemonConfigReport.php';

final class DockerDaemonConfigReportTest extends TestCase
{
    public function testDaemonAgeNotesAndCountersRespectHierarchyAndOldestProcess(): void
    {
        $home = $this->pmssMakeTempDir('pmss-docker-daemon-age-');
        $uid = fileowner($home);
        $accounts = [['name' => 'fixtur01', 'enabled' => true, 'account' => ['uid' => $uid, 'dir' => $home]],
            ['name' => 'fixtur02', 'enabled' => false], ['name' => 'fixtur03', 'enabled' => true, 'account' => null]];
        $processes = ['rc' => 0, 'stdout' => "$uid 100\n$uid 10\n"];
        $report = \pmssDockerDaemonConfigReport($accounts, 'v2', $processes, 2000);
        $this->pmssAssertArraySubsetSame(['enumerated' => 3, 'docker_enabled' => 2, 'checked' => 1, 'unchecked' => 1,
            'daemon_state_available' => true], $report);
        $this->assertSame(['running_without_config'], $report['findings'][0]['codes']);
        $path = $this->pmssWriteFile($home.'/.config/docker/daemon.json', '{}');
        foreach ([1902 => [], 1903 => ['file_newer_than_daemon'], 1800 => []] as $mtime => $expected) {
            touch($path, $mtime);
            clearstatcache(true, $path);
            $before = lstat($path);
            $v2 = \pmssDockerDaemonConfigReport([$accounts[0]], 'v2', $processes, 2000);
            $this->assertSame($expected, $v2['findings'][0]['codes'] ?? []);
            $this->assertSame($before['mtime'], filemtime($path));
            $this->assertSame('{}', file_get_contents($path));
        }
        foreach (['v1', 'unknown'] as $hierarchy) {
            $report = \pmssDockerDaemonConfigReport([$accounts[0]], $hierarchy, $processes, 2000);
            $this->assertSame([], $report['findings']);
            $this->assertFalse($report['daemon_state_available']);
        }
        $report = \pmssDockerDaemonConfigReport([$accounts[0]], 'v2', ['rc' => 2], 2000);
        $this->assertFalse($report['daemon_state_available']);
        $this->assertSame([], $report['findings']);
        $this->assertSame(0, \pmssDockerDaemonConfigReport([], 'v1', null, 2000)['enumerated']);
    }

    public function testProcessFailuresAndMalformedRowsCannotCertifyDaemonState(): void
    {
        foreach ([null, ['rc' => 2], ['rc' => 1, 'stdout' => 'error'], ['rc' => 1, 'stderr' => 'failed'], ['rc' => 0, 'stdout' => 'bad row'],
            ['rc' => 0, 'stdout' => '12 9999999999999999999999999999']] as $input) {
            $this->assertSame(null, \pmssDockerDaemonConfigStarts($input, 2000));
        }
        foreach ([['rc' => 1, 'stdout' => ''], ['rc' => 0, 'stdout' => '']] as $input) {
            $this->assertSame([], \pmssDockerDaemonConfigStarts($input, 2000));
        }
        $this->assertSame([1234 => 1900], \pmssDockerDaemonConfigStarts(['rc' => 0, 'stdout' => ' 1234 100 '], 2000));
    }

    public function testForeignDirectoryAndFileOwnershipAndUnreadableHomeAreReported(): void
    {
        $home = $this->pmssMakeTempDir('pmss-docker-config-owner-');
        $path = $this->pmssWriteFile($home.'/.config/docker/daemon.json', '{}');
        $script = <<<'PHP'
namespace DockerConfigOwnershipFixture;
function lstat($path) {
    $foreign = $GLOBALS['kind'] === 'directory' && basename($path) === 'docker';
    return ['mode' => 0040700, 'uid' => $GLOBALS['uid'] + ($foreign ? 1 : 0)];
}
function is_readable($path) { return $GLOBALS['kind'] !== 'home'; }
function is_file($path) { return true; }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/agentDiagnostics/dockerDaemonConfig.php', 'DockerConfigOwnershipFixture');
        $script .= <<<'PHP'
$result = [];
$home = getenv('PMSS_TEST_DOCKER_HOME');
// Directory stats simulate account ownership; the real file has a different UID.
$GLOBALS['uid'] = \fileowner($home) + 1;
foreach (['directory', 'file', 'home'] as $kind) {
    $GLOBALS['kind'] = $kind;
    $result[] = pmssDockerDaemonConfigInspect(['uid' => $GLOBALS['uid'], 'dir' => $home])['reason'];
}
echo json_encode($result);
PHP;
        $this->assertSame(['config_dir_foreign_owner', 'unchecked', 'unchecked'],
            $this->pmssRunInlinePhpJson($script, ['PMSS_TEST_DOCKER_HOME' => $home]));
        $this->assertSame('{}', file_get_contents($path));
    }

    public function testCliAndCatalogUseReadOnlyAccountEnumerationAndRootGuard(): void
    {
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/util/dockerDaemonConfigCheck.php',
            ['requireRoot()', 'pmssRequireHomeMounted(', 'pmssManagedHomeUsersList()', 'pmssUserDockerEnabled(',
                'pmssUserAccountLookup(', 'pmssCgroupMode()', 'ps -C dockerd -o uid=,etimes=',
                "exit(\$report['enumerated'] === 0 ? 1 : 0);"], ['listUsers.php', 'new users(', 'ConfigConverge(']);
        $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/agentDiagnostics/catalog.php',
            ["'docker_daemon_config'", "'util/dockerDaemonConfigCheck.php'"]);
    }

    public function testEmptyCliPrintsCountsBeforeFailingWithoutHostQueries(): void
    {
        $source = $this->pmssReadRepoFile('scripts/util/dockerDaemonConfigCheck.php');
        $script = <<<'PHP'
namespace DockerConfigEmptyCliFixture;
class UserConfigStore {}
function pmssTestModeEnabled() { return true; }
function pmssRequireHomeMounted($context) {}
function pmssManagedHomeUsersList() { return []; }
function pmssCgroupMode() { return 'v1'; }
PHP;
        $script .= str_replace('__DIR__', var_export(dirname($this->pmssRepoPath('scripts/util/dockerDaemonConfigCheck.php')), true),
            substr($source, strpos($source, '<?php') + 5));
        $root = $this->pmssMakeTempDir('pmss-docker-config-empty-cli-');
        $harness = $root.'/check.php';
        $this->pmssWriteExecutablePhpFile($harness, $script);
        $result = $this->pmssExecShellCommand($this->pmssBuildArgvCommand([PHP_BINARY, $harness]), [], '2>/dev/null');
        $this->assertSame(1, $result['rc']);
        $this->pmssAssertArraySubsetSame(['enumerated' => 0, 'docker_enabled' => 0, 'checked' => 0, 'unchecked' => 0,
            'daemon_state_available' => false, 'findings' => []], $this->pmssDecodeJsonArray($result['output']));
    }
}
