<?php
namespace PMSS\Tests;

/** Verify rejected regular-file acquisition clears metadata before cleanup in both filesystem copies. */
require_once __DIR__.'/../../testing/CaseRowsTestCase.php';
require_once __DIR__.'/../../testing/streamFixture.php';
require_once __DIR__.'/../../runtime/filesystem.php';
require_once dirname(__DIR__, 4).'/etc/skel/bin/pmssSupport/localFilesystem.php';

class VerifiedOpenMetadataSafetyTest extends FunctionObservationTestCase
{
    /** A pre-acquisition fault owns no stream and cannot enter later probes or cleanup. */
    public function testEarlyFaultsStopAcquisitionBeforePendingOperations(): void
    {
        $expected = [];
        foreach ([['cache'], ['cache', 'lstat'], ['cache', 'lstat', 'open'], ['open']] as $events) {
            $expected = array_merge($expected, ...array_fill(0, 6, [
                [null, true, null, false, $events],
                [true, true, ['dev' => 1, 'ino' => 2], true, ['cache', 'lstat', 'open', 'match']],
            ]));
        }
        foreach (['pmss', 'pmssSupportLocal'] as $prefix) {
            $this->assertSame($expected, $this->pmssRunInlinePhpJson(
                $this->pmssObservationFunctionsFixture('VerifiedOpenEarlyFaultFixture', [$prefix.'RegularFileOpenVerified',
                    $prefix.'StreamHandleIsOpen', $prefix.'FilesystemPathHasNulByte', 'pmssFilesystemStatHasIdentity'],
                    'require_once '.var_export(__DIR__.'/../../testing/processFailureFixture.php', true).';'.str_replace('__PREFIX__', $prefix, <<<'PHP'
function clearstatcache($clear, $path) { observe('cache'); }
function lstat($path) { return observe('lstat', $GLOBALS['snapshot']); }
function __PREFIX__LockFileHandleMatchesPath($handle, $path, $entry, &$metadata) {
    $metadata = ['dev' => 1, 'ino' => 2];
    return observe('match', true);
}
function fclose($handle) { observe('close'); return \fclose($handle); }
PHP
                        .\pmssTestingMemoryStreamOpenSource('observe("open");', '$GLOBALS["stream"]')
                    ), ['observe', 'operationCaptureObserve', 'warningsThrow'])
                .$this->pmssObservationRowsSource(str_replace('__OPENER__', $prefix.'RegularFileOpenVerified', <<<'PHP'
warningsThrow();
$GLOBALS['snapshot'] = ['mode' => 0100644, 'dev' => 1, 'ino' => 2];
foreach ([[false, 'cache'], [false, 'lstat'], [false, 'open'], [true, 'open']] as [$supplied, $phase]) {
    foreach (\pmssTestingPhaseFaults(['cache', 'lstat', 'open', 'match', 'close'],
        'first acquisition', 'pending acquisition', $phase) as [, $failure, $GLOBALS['faults']]) {
        $GLOBALS['stream'] = null; $metadata = ['stale' => true];
        [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\__OPENER__',
            ['/fixture/state', $supplied ? $GLOBALS['snapshot'] : null, &$metadata]);
        $rows[] = [$result, $caught === $failure, $metadata, is_resource($GLOBALS['stream']), $events];
        // Fixture-owned memory streams are cleaned even if acquisition unexpectedly progressed.
        \pmssTestingStreamLeaksClose([$GLOBALS['stream']]);
        // A failed attempt must leave the next observed acquisition free to transfer ownership.
        $GLOBALS['faults'] = []; $metadata = ['stale' => true];
        [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\__OPENER__',
            ['/fixture/state', null, &$metadata]);
        $rows[] = [is_resource($result) && $result === $GLOBALS['stream'], $caught === null,
            $metadata, is_resource($GLOBALS['stream']), $events];
        \pmssTestingStreamLeaksClose([$GLOBALS['stream']]);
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
                $expected[] = [true, false, true, ['dev' => 1, 'ino' => 2], null, true,
                    array_merge($supplied ? [] : ['cache', 'lstat'], [['open', '/fixture/state', 'rbn'], 'match'])];
            }
        }
        foreach (['pmss', 'pmssSupportLocal'] as $prefix) {
            // Intercept metadata and cleanup faults using private memory handles.
            $this->assertSame($expected, $this->pmssRunInlinePhpJson(
                $this->pmssObservationFunctionsFixture('VerifiedOpenMetadataFixture', [$prefix.'RegularFileOpenVerified', $prefix.'StreamHandleIsOpen', 'pmssFilesystemStatHasIdentity'],
                    str_replace('__PREFIX__', $prefix, <<<'PHP'
use function pmssTestingStreamLeaksClose;
function clearstatcache($clear, $path) { observe('cache'); }
function lstat($path) { return observe('lstat', $GLOBALS['snapshot']); }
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
                        .\pmssTestingMemoryStreamOpenSource('observe(["open", $path, $mode], null, "open");', '$GLOBALS["stream"]')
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
    // Neither rejection nor a cleanup fault may poison the next caller's metadata or stream.
    $GLOBALS['match'] = true; $GLOBALS['retired'] = false; $GLOBALS['cleanup'] = 'ok';
    $GLOBALS['matchFault'] = $GLOBALS['cleanupFault'] = null; $GLOBALS['metadata'] = ['stale' => true];
    [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\__OPENER__',
        ['/fixture/state', $supplied ? $GLOBALS['snapshot'] : null, &$GLOBALS['metadata']]);
    $rows[] = [is_resource($result) && $result === $GLOBALS['stream'], $result === false,
        is_resource($GLOBALS['stream']), $GLOBALS['metadata'], null, $caught === null, $events];
    pmssTestingStreamLeaksClose([$GLOBALS['stream']]);
}
PHP
            ))), $prefix.' acquisition');
        }
    }
}
