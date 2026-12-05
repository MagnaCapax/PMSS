<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once __DIR__.'/../../user/qbittorrentBuildProbe.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/qbittorrentBuildProbe.php';

/** Check both executable boundaries without creating profiles or starting children. */
class QbittorrentBuildInputSafetyTest extends TestCase
{
    public function testMalformedBinaryPathsStopBeforeAnyProfileOrProcessOperation(): void
    {
        $paths = ['', "\0", "\0/fixture/qbittorrent-nox", "/fixture/qbit\0torrent-nox",
            "/fixture/qbittorrent-nox\0", " \0/fixture/qbittorrent-nox\0 "];
        $this->assertSame(array_fill(0, 2 * count($paths), [null, []]), $this->observeProbes($paths));
    }

    public function testValidPathsKeepExactLaunchArgumentsAndFailedLaunchProfileCleanup(): void
    {
        // Shell quoting, relative names and surrounding whitespace remain caller policy.
        $paths = ['/fixture/qbittorrent-nox', 'relative build', ' /fixture/qbittorrent-nox ',
            "/fixture/qbt'build", '/fixture/qbt;echo fixture', '0'];
        $profile = '/fixture/pmss-qbt-probe-'.str_repeat('78', 8);
        $expected = [];
        foreach ($paths as $path) {
            $env = ['PATH' => '/fixture/bin:/usr/bin', 'HOME' => $profile,
                'XDG_CONFIG_HOME' => $profile.'/.config', 'XDG_DATA_HOME' => $profile.'/.local/share',
                'XDG_CACHE_HOME' => $profile.'/.cache'];
            $expected[] = [null, [
                ['temp'], ['random', 8], ['mkdir', $profile, 0700], ['env', 'PATH'],
                ['launch', 'exec setsid '.escapeshellarg($path).' --version',
                    [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
                    $profile, $env],
                ['clean', $profile],
            ]];
        }
        $this->assertSame(array_merge($expected, $expected), $this->observeProbes($paths));
    }

    /** Export each implementation into intercepted profile and process operations. */
    private function observeProbes(array $paths): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('BuildProbeInputFixture', ['observe']).<<<'PHP'
function sys_get_temp_dir() { return observe(['temp'], '/fixture', 'temp'); }
function random_bytes($length) { return observe(['random', $length], str_repeat('x', $length), 'random'); }
function mkdir($path, $mode) { return observe(['mkdir', $path, $mode], true, 'mkdir'); }
function getenv($key) { return observe(['env', $key], '/fixture/bin:/usr/bin', 'env'); }
function proc_open($command, $descriptors, &$pipes, $cwd, $env) {
    return observe(['launch', $command, $descriptors, $cwd, $env], false, 'launch');
}
function profileClean($path) { observe(['clean', $path], null, 'clean'); }
PHP;
        $script .= \pmssTestingFunctionExports(['pmssQbittorrentBuildProbe', 'pmssQbittorrentFrontendBuildProbe'],
            'BuildProbeInputFixture', ['pmssQbittorrentBuildProbeClean' => 'profileClean',
                'pmssQbittorrentFrontendBuildProbeClean' => 'profileClean']);
        $script .= '$paths = '.var_export($paths, true).';'.<<<'PHP'
$rows = [];
foreach (['pmssQbittorrentBuildProbe', 'pmssQbittorrentFrontendBuildProbe'] as $probe) {
    foreach ($paths as $path) {
        $GLOBALS['events'] = [];
        $result = (__NAMESPACE__.'\\'.$probe)($path);
        $rows[] = [$result, $GLOBALS['events']];
    }
}
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }
}
