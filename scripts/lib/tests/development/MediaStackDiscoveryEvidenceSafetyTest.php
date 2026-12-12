<?php
/** Verify native installation evidence in media-stack app discovery without account filesystem I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

final class MediaStackDiscoveryEvidenceSafetyTest extends TestCase
{
    private const APPS = ['sonarr', 'radarr', 'prowlarr', 'sabnzbd', 'cloudplow', 'jellyfin', 'autobrr'];

    public function testMalformedProbesCannotCertifyInstallationOrConsumeInputs(): void
    {
        $this->assertSame([[array_fill(0, 48, [[], $this->events(false)]), 0], true, false, 0, 0, 0],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('true', static function ($containers, $stream) {
    $rows = [];
    // Isolate each boundary so a valid result from the other cannot hide a coercion.
    foreach (['directory', 'file'] as $phase) {
        foreach (array_merge([null, 0, 1, -1, 0.0, 1.0, 1.5, INF, -INF, NAN, '', '0', '1', 'true', 'false'], $containers) as $value) {
            $rows[] = discoveryObserve($phase === 'directory' ? $value : false,
                $phase === 'file' ? $value : false);
        }
    }
    return [$rows, ftell($stream)];
}));
PHP
            ));
    }

    public function testNativeBooleansKeepSelectionOrderAndShortCircuiting(): void
    {
        $this->assertSame([
            [[], $this->events(false)],
            [self::APPS, $this->events(false)],
            [self::APPS, $this->events(true)],
            [self::APPS, $this->events(true)],
        ], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach ([[false, false], [false, true], [true, false], [true, true]] as [$directory, $file]) {
    $rows[] = discoveryObserve($directory, $file);
}
echo json_encode($rows);
PHP
        ));
    }

    public function testMalformedDirectoryEvidenceStillAllowsANativeBinaryMatch(): void
    {
        $this->assertSame(array_fill(0, 6, [self::APPS, $this->events(false)]),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach ([null, 0, 1, '', 'true', []] as $directory) $rows[] = discoveryObserve($directory, true);
echo json_encode($rows);
PHP
            ));
    }

    public function testDirectorySuccessSkipsMalformedBinaryEvidence(): void
    {
        $this->assertSame(array_fill(0, 6, [self::APPS, $this->events(true)]),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach ([null, 0, 1, '', 'true', []] as $file) $rows[] = discoveryObserve(true, $file);
echo json_encode($rows);
PHP
            ));
    }

    public function testProbeFaultsRetainIdentityAndStopDiscovery(): void
    {
        $this->assertSame([[true, ['directory']], [true, ['directory']],
            [true, ['directory', 'file']], [true, ['directory', 'file']]],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (['directory', 'file'] as $phase) {
    foreach (caseKinds([$phase => 'fixture fault']) as $type) {
        [$result, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\discoveryObserve', [false, false]);
        $rows[] = [$result === null && $caught === $GLOBALS['faults'][$phase], $GLOBALS['events']];
    }
}
echo json_encode($rows);
PHP
            ));
    }

    /** The existing characterization test pins probe paths; here pin probe count and precedence. */
    private function events(bool $directorySuccess): array
    {
        return array_merge(...array_fill(0, 7, $directorySuccess ? ['directory'] : ['directory', 'file']));
    }

    /** Intercept scripts/lib/mediaStackWatchdogObserve.php probes, including both throwable families. */
    private function fixture(): string
    {
        return \PMSS\Testing\ProcessFixture\source('MediaStackDiscoveryEvidenceFixture', ['observe', 'caseKinds', 'operationObserve'])
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function is_dir($path) { return observe('directory', $GLOBALS['directory'], 'directory'); }
function is_file($path) { return observe('file', $GLOBALS['file'], 'file'); }
function discoveryObserve($directory, $file) {
    $GLOBALS['directory'] = $directory; $GLOBALS['file'] = $file;
    return operationObserve(static function () { return array_keys(pmssMediaStackWatchdogExpectedApps('/fixture/home')); });
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/mediaStackWatchdogObserve.php', 'MediaStackDiscoveryEvidenceFixture');
    }
}
