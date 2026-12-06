<?php
/** Verify corrupt media-stack port observations without accessing account files or ports. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

final class MediaStackPortInputSafetyTest extends TestCase
{
    /** Intercept every observation and refuse accidental reservation or publication. */
    private function observe(array $cases): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('MediaStackPortInputFixture', ['observe', 'operationObserve']).<<<'PHP'
function realpath($path) { return observe(['realpath', $path], $path, 'realpath'); }
function filesize($path) {
    return observe(['filesize', $path], $GLOBALS['content'] === null ? false : strlen($GLOBALS['content']), 'filesize');
}
function pmssReadRegularFileContents($path) {
    return observe(['read', $path], $GLOBALS['content'], 'read');
}
function is_dir($path) { return observe(['is_dir', $path], true, 'is_dir'); }
function is_link($path) { return observe(['is_link', $path], false, 'is_link'); }
function pmssPortManagerAssignServicePort() { throw new \RuntimeException('Unexpected allocation'); }
function pmssReplaceAccountFileWithLegacyFallback() { throw new \RuntimeException('Unexpected publication'); }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/mediaStackPorts.php', 'MediaStackPortInputFixture');
        $script .= '$cases = '.var_export($cases, true).';'.<<<'PHP'
set_error_handler(static function ($severity, $message) { throw new \RuntimeException($message); });
$results = [];
foreach ($cases as [$operation, $home, $app, $content, $relative]) {
    $GLOBALS['content'] = $content;
    $definition = pmssMediaStackPortDefinitions()[$app];
    if ($relative !== null) $definition['path'] = $relative;
    $results[] = $operation === 'ensure' ? operationObserve(__NAMESPACE__.'\\pmssMediaStackPortsEnsure', ['fixtur01', $home])
        : operationObserve(__NAMESPACE__.'\\pmssMediaStackConfiguredPortRead', [$home, $definition]);
}
echo json_encode($results);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }

    public function testMalformedPathsStopBeforeFilesystemOrAllocation(): void
    {
        $cases = [];
        foreach (["\0", "\0/fixture/fixtur01", "/fixture/\0fixtur01", "/fixture/fixtur01\0", "/fixture/\0/fixtur01/"] as $home) {
            $cases[] = ['read', $home, 'radarr', '<Port>23001</Port>', null];
            $cases[] = ['ensure', $home, 'radarr', null, null];
        }
        foreach (["\0", "\0config.xml", "config\0.xml", "config.xml\0", ".config/\0/config.xml"] as $relative) {
            $cases[] = ['read', '/fixture/fixtur01', 'radarr', '<Port>23001</Port>', $relative];
        }
        $this->assertSame(array_map(static function (array $case): array {
            return [$case[0] === 'ensure' ? [] : null, []];
        }, $cases), $this->observe($cases));
    }

    public function testCorruptConfigurationsCannotCertifyAnOtherwiseValidPort(): void
    {
        $cases = [];
        foreach (['sabnzbd' => "port = 23001\n", 'radarr' => '<Port>23001</Port>', 'openclaw' => "23001\n"] as $app => $content) {
            foreach (["\0".$content, $content."\0", $content."\nother=\0", substr_replace($content, "\0", 2, 0)] as $corrupt) {
                $cases[] = ['read', '/fixture/fixtur01', $app, $corrupt, null];
            }
        }
        $this->assertSame(array_fill(0, count($cases), [null, ['realpath', 'realpath', 'filesize', 'read']]),
            array_map(static function (array $row): array {
                return [$row[0], array_column($row[1], 0)];
            }, $this->observe($cases)));
    }

    public function testOrdinaryInputsKeepPortsAndObservationOrder(): void
    {
        $samples = [
            ['sabnzbd', "port = 23001\n", 23001], ['autobrr', "port = \"23002\"\n", 23002],
            ['radarr', '<Port>2000</Port>', 2000], ['radarr', '<Port>38000</Port>', 38000],
            ['jellyfin', '<InternalHttpPort>23003</InternalHttpPort>', 23003],
            ['openclaw', "23004\r\n", 23004], ['radarr', '<Port>1999</Port>', null],
            ['radarr', '<Port>38001</Port>', null], ['openclaw', 'invalid', null],
            ['radarr', '', null], ['radarr', null, null],
        ];
        $cases = [];
        foreach ($samples as [$app, $content]) $cases[] = ['read', '/fixture/fixtur01/', $app, $content, null];
        $expected = [];
        foreach ($samples as [$app, $content, $port]) {
            $stages = ['realpath', 'realpath', 'filesize'];
            if ($content !== null && $content !== '') $stages[] = 'read';
            $expected[] = [$port, $stages, '/fixture/fixtur01'];
        }
        $this->assertSame($expected, array_map(static function (array $row): array {
            return [$row[0], array_column($row[1], 0), $row[1][0][1]];
        }, $this->observe($cases)));
    }
}
