<?php
namespace PMSS\Tests;

/** Verify rejected regular-file acquisition clears metadata before cleanup in both filesystem copies. */
require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../runtime/filesystemStream.php';
require_once dirname(__DIR__, 4).'/etc/skel/bin/pmssSupport/localFilesystem.php';

class VerifiedOpenMetadataSafetyTest extends TestCase
{
    public function testMetadataTransfersOnlyWithVerifiedStreams(): void
    {
        $cases = [[true, 'ok'], [false, 'ok'], [false, 'false'],
            [false, 'RuntimeException'], [false, 'Error'], ['RuntimeException', 'ok'],
            ['Error', 'ok'], ['RuntimeException', 'Error'], ['Error', 'RuntimeException']];
        foreach (['pmss', 'pmssSupportLocal'] as $prefix) {
            $results = $this->observeAcquisition($prefix, $cases);
            $this->assertSame(count($cases) * 2, count($results));
            $index = 0;
            foreach ($cases as [$match, $cleanup]) {
                foreach ([false, true] as $supplied) {
                    $success = $match === true;
                    $events = $supplied ? [] : ['cache', 'lstat'];
                    $events[] = ['open', '/fixture/state', 'rbn'];
                    $events[] = 'match';
                    if (!$success) $events[] = ['close', null];
                    // The original matcher fault propagates unless cleanup raises its own fault.
                    $fault = !$success && in_array($cleanup, ['RuntimeException', 'Error'], true)
                        ? 'cleanup' : (is_string($match) ? 'match' : null);
                    $this->assertSame([$success, $match === false && $fault === null, $success || $cleanup === 'false',
                        $success ? ['dev' => 1, 'ino' => 2] : null, $fault, true, $events],
                        $results[$index++], $prefix.' acquisition case '.($index - 1));
                }
            }
        }
    }

    /** Intercept metadata and cleanup faults; all acquired streams are private memory handles. */
    private function observeAcquisition(string $prefix, array $cases): array
    {
        $script = 'namespace VerifiedOpenMetadataFixture; require '.var_export(dirname(__DIR__, 2).'/testing/filesystem.php', true).';'.str_replace('__PREFIX__', $prefix, <<<'PHP'
use function pmssTestingMemoryStreamCreate, pmssTestingOperationCapture, pmssTestingStreamLeaksClose;
function clearstatcache($clear, $path) { $GLOBALS['events'][] = 'cache'; }
function lstat($path) { $GLOBALS['events'][] = 'lstat'; return $GLOBALS['snapshot']; }
function fopen($path, $mode) {
    $GLOBALS['events'][] = ['open', $path, $mode];
    return $GLOBALS['stream'] = pmssTestingMemoryStreamCreate();
}
function fclose($handle) {
    $GLOBALS['events'][] = ['close', $GLOBALS['metadata']];
    if ($GLOBALS['cleanup'] === 'false') return false;
    \fclose($handle);
    if ($GLOBALS['cleanupFault'] !== null) throw $GLOBALS['cleanupFault'];
    return true;
}
function __PREFIX__FilesystemPathHasNulByte($path) { return strpos($path, "\0") !== false; }
function __PREFIX__LockFileHandleMatchesPath($handle, $path, $entry, &$metadata) {
    $GLOBALS['events'][] = 'match';
    $metadata = ['dev' => 1, 'ino' => 2];
    if ($GLOBALS['matchFault'] !== null) throw $GLOBALS['matchFault'];
    return $GLOBALS['match'];
}
PHP
        );
        $script .= \pmssTestingFunctionExports([$prefix.'RegularFileOpenVerified', $prefix.'StreamHandleIsOpen'],
            'VerifiedOpenMetadataFixture');
        $script .= str_replace('__OPENER__', $prefix.'RegularFileOpenVerified', <<<'PHP'
$results = [];
$GLOBALS['snapshot'] = ['mode' => 0100644, 'dev' => 1, 'ino' => 2];
foreach (json_decode(getenv('PMSS_TEST_VERIFIED_OPEN_METADATA'), true) as [$match, $cleanup]) {
    foreach ([false, true] as $supplied) {
        $GLOBALS['events'] = []; $GLOBALS['stream'] = null;
        $GLOBALS['metadata'] = ['stale' => true];
        $GLOBALS['match'] = $match; $GLOBALS['cleanup'] = $cleanup;
        $GLOBALS['matchFault'] = is_string($match) ? new $match('match failure') : null;
        $GLOBALS['cleanupFault'] = in_array($cleanup, ['RuntimeException', 'Error'], true)
            ? new $cleanup('cleanup failure') : null;
        [$result, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\__OPENER__',
            ['/fixture/state', $supplied ? $GLOBALS['snapshot'] : null, &$GLOBALS['metadata']]);
        $fault = $caught === null ? null : ($caught === $GLOBALS['cleanupFault'] ? 'cleanup' : 'match');
        $expectedFault = $fault === null ? null : $GLOBALS[$fault.'Fault'];
        $results[] = [is_resource($result) && $result === $GLOBALS['stream'], $result === false,
            is_resource($GLOBALS['stream']), $GLOBALS['metadata'], $fault, $caught === $expectedFault, $GLOBALS['events']];
        // Successful transfers and simulated false closes remain live until after observation.
        pmssTestingStreamLeaksClose([$GLOBALS['stream']]);
    }
}
echo json_encode($results);
PHP
        );
        return $this->pmssRunInlinePhpJson($script, ['PMSS_TEST_VERIFIED_OPEN_METADATA' => json_encode($cases)]);
    }
}
