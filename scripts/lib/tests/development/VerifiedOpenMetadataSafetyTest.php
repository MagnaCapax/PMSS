<?php
namespace PMSS\Tests;

/** Verify rejected regular-file acquisition clears metadata before cleanup in both filesystem copies. */
require_once __DIR__.'/../../testing/CaseRowsTestCase.php';
require_once __DIR__.'/../../runtime/filesystem.php';
require_once dirname(__DIR__, 4).'/etc/skel/bin/pmssSupport/localFilesystem.php';

class VerifiedOpenMetadataSafetyTest extends FunctionObservationTestCase
{
    /** A pre-acquisition fault owns no stream and cannot enter later probes or cleanup. */
    public function testEarlyFaultsStopAcquisitionBeforePendingOperations(): void
    {
        $expected = [];
        foreach ([['cache'], ['cache', 'lstat'], ['cache', 'lstat', 'open'], ['open']] as $events) {
            $expected = array_merge($expected, array_fill(0, 6, [null, true, null, false, $events]));
        }
        foreach (['pmss', 'pmssSupportLocal'] as $prefix) {
            $this->assertSame($expected, $this->pmssRunInlinePhpJson(
                $this->pmssObservationFunctionsFixture('VerifiedOpenEarlyFaultFixture', [$prefix.'RegularFileOpenVerified',
                    $prefix.'StreamHandleIsOpen', $prefix.'FilesystemPathHasNulByte', 'pmssFilesystemStatHasIdentity'],
                    str_replace('__PREFIX__', $prefix, <<<'PHP'
function clearstatcache($clear, $path) { observe('cache'); }
function lstat($path) { return observe('lstat', $GLOBALS['snapshot']); }
function fopen($path, $mode) {
    observe('open');
    return $GLOBALS['stream'] = \pmssTestingMemoryStreamCreate();
}
function __PREFIX__LockFileHandleMatchesPath($handle, $path, $entry, &$metadata) { return observe('match', true); }
function fclose($handle) { observe('close'); return \fclose($handle); }
PHP
                    ), ['observe', 'operationCaptureObserve', 'warningsThrow'])
                .$this->pmssObservationRowsSource(str_replace('__OPENER__', $prefix.'RegularFileOpenVerified', <<<'PHP'
warningsThrow();
$GLOBALS['snapshot'] = ['mode' => 0100644, 'dev' => 1, 'ino' => 2];
foreach ([[false, 'cache'], [false, 'lstat'], [false, 'open'], [true, 'open']] as [$supplied, $phase]) {
    foreach ([\RuntimeException::class, \Error::class] as $kind) {
        foreach ([null, new \RuntimeException('pending acquisition'), new \Error('pending acquisition')] as $pending) {
            $failure = new $kind('first acquisition');
            $later = array_slice(['cache', 'lstat', 'open', 'match', 'close'],
                array_search($phase, ['cache', 'lstat', 'open', 'match', 'close'], true) + 1);
            $GLOBALS['faults'] = [$phase => $failure] + array_fill_keys($later, $pending);
            $GLOBALS['stream'] = null; $metadata = ['stale' => true];
            [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\__OPENER__',
                ['/fixture/state', $supplied ? $GLOBALS['snapshot'] : null, &$metadata]);
            $rows[] = [$result, $caught === $failure, $metadata, is_resource($GLOBALS['stream']), $events];
            // Fixture-owned memory streams are cleaned even if acquisition unexpectedly progressed.
            \pmssTestingStreamLeaksClose([$GLOBALS['stream']]);
        }
    }
}
PHP
            ))), $prefix.' early acquisition faults');
        }
    }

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
            $this->assertSame($expected, $this->pmssRunInlinePhpJson(
                $this->pmssObservationFunctionsFixture('VerifiedOpenMetadataFixture', [$prefix.'RegularFileOpenVerified', $prefix.'StreamHandleIsOpen', 'pmssFilesystemStatHasIdentity'],
                    str_replace('__PREFIX__', $prefix, <<<'PHP'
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
                    ), ['observe', 'operationCaptureObserve'])
                .CaseRowsTestCase::pmssObservationCasesSource($cases, str_replace('__OPENER__', $prefix.'RegularFileOpenVerified', <<<'PHP'
$GLOBALS['snapshot'] = ['mode' => 0100644, 'dev' => 1, 'ino' => 2];
foreach ($cases as [$match, $cleanup, $supplied, $retired]) {
    $GLOBALS['stream'] = null;
    $GLOBALS['metadata'] = ['stale' => true];
    $GLOBALS['matchFault'] = is_string($match) ? new $match('match failure') : null;
    $GLOBALS['cleanupFault'] = in_array($cleanup, ['RuntimeException', 'Error'], true)
        ? new $cleanup('cleanup failure') : null;
    [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\__OPENER__', ['/fixture/state', $supplied ? $GLOBALS['snapshot'] : null, &$GLOBALS['metadata']]);
    $fault = $caught === null ? null : ($caught === $GLOBALS['cleanupFault'] ? 'cleanup' : 'match');
    $rows[] = [is_resource($result) && $result === $GLOBALS['stream'], $result === false,
        is_resource($GLOBALS['stream']), $GLOBALS['metadata'], $fault,
        $caught === ($fault === null ? null : $GLOBALS[$fault.'Fault']), $events];
    // Successful transfers and simulated false closes remain live until after observation.
    pmssTestingStreamLeaksClose([$GLOBALS['stream']]);
}
PHP
            ))), $prefix.' acquisition');
        }
    }
}
