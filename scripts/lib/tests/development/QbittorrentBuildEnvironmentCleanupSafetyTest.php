<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../user/qbittorrentBuildProbe.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/qbittorrentBuildProbe.php';

/** Environment setup faults never create real profiles or start real children. */
class QbittorrentBuildEnvironmentCleanupSafetyTest extends TestCase
{
    public function testBothProbesOwnProfilesDuringEnvironmentSetup(): void
    {
        $cases = [
            [false, '/fixture/bin', null, null],
            [true, false, null, null], [true, '', null, null], [true, '0', null, null],
            [true, '/fixture/bin:/usr/bin', null, null], [true, ' /fixture/bin ', null, null],
            [true, false, 'RuntimeException', null], [true, false, 'Error', null],
            [true, false, 'RuntimeException', 'Error'], [true, false, 'Error', 'RuntimeException'],
        ];
        $script = 'namespace BuildProbeEnvironmentFixture; require_once '.var_export(dirname(__DIR__, 2).'/testing/filesystem.php', true).';'.<<<'PHP'
use function pmssTestingOperationCapture;
function sys_get_temp_dir() { return '/fixture'; }
function random_bytes($length) { return str_repeat('x', $length); }
function mkdir($path, $mode) {
    $GLOBALS['events'][] = ['mkdir', $path, $mode];
    return $GLOBALS['mkdirOk'];
}
function getenv($name) {
    $GLOBALS['events'][] = ['environment', $name];
    if ($GLOBALS['environmentFault'] !== null) throw $GLOBALS['environmentFault'];
    return $GLOBALS['path'];
}
function proc_open($command, $descriptors, &$pipes, $cwd, $env) {
    $GLOBALS['events'][] = ['launch', $command, $descriptors, $cwd, $env];
    return false;
}
function profileClean($profile) {
    $GLOBALS['events'][] = ['clean', $profile];
    if ($GLOBALS['cleanupFault'] !== null) throw $GLOBALS['cleanupFault'];
}
PHP;
        $script .= \pmssTestingFunctionExports(['pmssQbittorrentBuildProbe',
            'pmssQbittorrentFrontendBuildProbe'], 'BuildProbeEnvironmentFixture',
            ['pmssQbittorrentBuildProbeClean' => 'profileClean', 'pmssQbittorrentFrontendBuildProbeClean' => 'profileClean']);
        $script .= '$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach (['pmssQbittorrentBuildProbe', 'pmssQbittorrentFrontendBuildProbe'] as $probe) {
    foreach ($cases as [$mkdirOk, $path, $environmentKind, $cleanupKind]) {
        $GLOBALS['events'] = [];
        $GLOBALS['mkdirOk'] = $mkdirOk; $GLOBALS['path'] = $path;
        $GLOBALS['environmentFault'] = $environmentKind === null ? null : new $environmentKind('environment');
        $GLOBALS['cleanupFault'] = $cleanupKind === null ? null : new $cleanupKind('cleanup');
        [$result, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\'.$probe, ['/fixture/qbittorrent-nox']);
        $rows[] = [$result, $caught === ($GLOBALS['cleanupFault'] ?? $GLOBALS['environmentFault']), $GLOBALS['events']];
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        $profile = '/fixture/pmss-qbt-probe-'.str_repeat('78', 8);
        foreach ($cases as [$mkdirOk, $path, $environmentKind]) {
            $expectedEvents = [['mkdir', $profile, 0700]];
            if ($mkdirOk) {
                $expectedEvents[] = ['environment', 'PATH'];
                if ($environmentKind === null) {
                    $expectedEvents[] = ['launch', 'exec setsid '.escapeshellarg('/fixture/qbittorrent-nox').' --version',
                        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
                        $profile, ['PATH' => $path ?: '/usr/bin:/bin', 'HOME' => $profile,
                            'XDG_CONFIG_HOME' => $profile.'/.config', 'XDG_DATA_HOME' => $profile.'/.local/share',
                            'XDG_CACHE_HOME' => $profile.'/.cache']];
                }
                // Only a successfully acquired profile authorizes cleanup, exactly once.
                $expectedEvents[] = ['clean', $profile];
            }
            $expected[] = [null, true, $expectedEvents];
        }
        $this->assertSame(array_merge($expected, $expected), $this->pmssRunInlinePhpJson($script));
    }
}
