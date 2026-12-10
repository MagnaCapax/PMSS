<?php
namespace PMSS\Tests;

/** Verify rejected regular-file acquisition clears metadata before cleanup in both filesystem copies. */
require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once __DIR__.'/../../runtime/filesystemStream.php';
require_once dirname(__DIR__, 4).'/etc/skel/bin/pmssSupport/localFilesystem.php';

class VerifiedOpenMetadataSafetyTest extends TestCase
{
    public function testMetadataTransfersOnlyWithVerifiedStreams(): void
    {
        $cases = $expected = [];
        foreach ([[true, 'ok'], [false, 'ok'], [false, 'false'],
            [false, 'RuntimeException'], [false, 'Error'], ['RuntimeException', 'ok'],
            ['Error', 'ok'], ['RuntimeException', 'Error'], ['Error', 'RuntimeException']] as [$match, $cleanup]) {
            foreach ([[false, false], [false, true], [true, false], [true, true]] as [$supplied, $retired]) {
                $cases[] = [$match, $cleanup, $supplied, $retired];
                $success = $match === true && !$retired;
                $events = $supplied ? [] : ['cache', 'lstat'];
                $events[] = ['open', '/fixture/state', 'rbn'];
                $events[] = 'match';
                if ($retired) $events[] = 'retire';
                if (!$success && !$retired) $events[] = ['close', null];
                // Retired streams skip cleanup; otherwise its fault still takes precedence.
                $fault = !$success && !$retired && in_array($cleanup, ['RuntimeException', 'Error'], true)
                    ? 'cleanup' : (is_string($match) ? 'match' : null);
                $expected[] = [$success, !$success && $fault === null, !$retired && ($success || $cleanup === 'false'),
                    $success ? ['dev' => 1, 'ino' => 2] : null, $fault, true, $events];
            }
        }
        foreach (['pmss', 'pmssSupportLocal'] as $prefix) {
            // Intercept metadata and cleanup faults using private memory handles.
            $script = \PMSS\Testing\ProcessFixture\source('VerifiedOpenMetadataFixture', ['observe', 'operationObserve']).str_replace('__PREFIX__', $prefix, <<<'PHP'
use function pmssTestingMemoryStreamCreate, pmssTestingStreamLeaksClose;
function clearstatcache($clear, $path) { observe('cache'); }
function lstat($path) { return observe('lstat', $GLOBALS['snapshot']); }
function fopen($path, $mode) {
    observe(['open', $path, $mode], null, 'open');
    return $GLOBALS['stream'] = pmssTestingMemoryStreamCreate();
}
function fclose($handle) {
    observe(['close', $GLOBALS['metadata']], null, 'close');
    if ($GLOBALS['cleanup'] === 'false') return false;
    \fclose($handle);
    if ($GLOBALS['cleanupFault'] !== null) throw $GLOBALS['cleanupFault'];
    return true;
}
function __PREFIX__FilesystemPathHasNulByte($path) { return strpos($path, "\0") !== false; }
function __PREFIX__LockFileHandleMatchesPath($handle, $path, $entry, &$metadata) {
    observe('match');
    $metadata = ['dev' => 1, 'ino' => 2];
    // Simulate a stream-stat callback retiring the acquired stream before returning or throwing.
    if ($GLOBALS['retired']) {
        observe('retire');
        \fclose($handle);
    }
    if ($GLOBALS['matchFault'] !== null) throw $GLOBALS['matchFault'];
    return $GLOBALS['match'];
}
PHP
            );
            $script .= \pmssTestingFunctionExports([$prefix.'RegularFileOpenVerified', $prefix.'StreamHandleIsOpen'],
                'VerifiedOpenMetadataFixture');
            $script .= '$cases = '.var_export($cases, true).';'.str_replace('__OPENER__', $prefix.'RegularFileOpenVerified', <<<'PHP'
$results = [];
$GLOBALS['snapshot'] = ['mode' => 0100644, 'dev' => 1, 'ino' => 2];
foreach ($cases as [$match, $cleanup, $supplied, $retired]) {
    $GLOBALS['stream'] = null;
    $GLOBALS['metadata'] = ['stale' => true];
    $GLOBALS['match'] = $match; $GLOBALS['cleanup'] = $cleanup;
    $GLOBALS['retired'] = $retired;
    $GLOBALS['matchFault'] = is_string($match) ? new $match('match failure') : null;
    $GLOBALS['cleanupFault'] = in_array($cleanup, ['RuntimeException', 'Error'], true)
        ? new $cleanup('cleanup failure') : null;
    [[$result, $caught], $events] = operationObserve('pmssTestingOperationCapture',
        [__NAMESPACE__.'\\__OPENER__', ['/fixture/state', $supplied ? $GLOBALS['snapshot'] : null, &$GLOBALS['metadata']]]);
    $fault = $caught === null ? null : ($caught === $GLOBALS['cleanupFault'] ? 'cleanup' : 'match');
    $expectedFault = $fault === null ? null : $GLOBALS[$fault.'Fault'];
    $results[] = [is_resource($result) && $result === $GLOBALS['stream'], $result === false,
        is_resource($GLOBALS['stream']), $GLOBALS['metadata'], $fault, $caught === $expectedFault, $events];
    // Successful transfers and simulated false closes remain live until after observation.
    pmssTestingStreamLeaksClose([$GLOBALS['stream']]);
}
echo json_encode($results);
PHP
            );
            $this->assertSame($expected, $this->pmssRunInlinePhpJson($script), $prefix.' acquisition');
        }
    }
}
