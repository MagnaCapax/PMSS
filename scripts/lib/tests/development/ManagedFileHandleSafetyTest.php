<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/streamFixture.php';
require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';

/** Verify acquisition ownership without opening or removing managed files. */
class ManagedFileHandleSafetyTest extends InputObservationTestCase
{
    public function testVerificationFailuresCloseStreamsBeforeOwnershipTransfers(): void
    {
        $checks = ['entry-stat', 'entry-regular', 'inode', 'opened-regular'];
        $cases = ['success' => 4, 'open-failed' => 0, 'entry-regular-failed' => 2,
            'mismatch' => 3, 'opened-regular-failed' => 4];
        foreach ($checks as $position => $phase) $cases[$phase] = $position + 1;
        $expected = [];
        foreach (['existing', 'temporary'] as $kind) {
            $path = $kind === 'existing' ? '/fixture/state' : '/fixture/state.pmss-tmp-'.str_repeat('61', 6);
            $opens = [[$path, $kind === 'existing' ? 'rbn' : 'xb', $kind === 'existing' ? 0022 : 0077]];
            foreach ($cases as $case => $count) {
                $throws = in_array($case, $checks, true);
                $events = array_merge(['open'], array_slice($checks, 0, $count));
                if ($case !== 'success' && $case !== 'open-failed') $events[] = 'close';
                $success = $case === 'success';
                $tmp = $kind === 'temporary' && $success ? $path : null;
                array_push($expected, ...array_fill(0, $throws ? 2 : 1,
                    [true, $success, $success, $tmp, 0022, $events, $opens, []]));
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->pmssObservationLibraryFixture('ManagedHandleFixture',
            'scripts/lib/runtime/filesystemStream.php', <<<'PHP'
function pmssUserFilePathIsSafe($path) { return true; }
function lstat($path) {
    return $GLOBALS['afterOpen'] ? observe('entry-stat', []) : [];
}
function pmssUserFileStatIsSingleRegular($stat) {
    if (!$GLOBALS['afterOpen']) return true;
    $phase = isset($stat['opened']) ? 'opened-regular' : 'entry-regular';
    return observe($phase, $GLOBALS['case'] !== $phase.'-failed');
}
function pmssLockFileHandleMatchesPath($handle, $path, $entry, &$opened) {
    $opened = ['opened' => true];
    return observe('inode', $GLOBALS['case'] !== 'mismatch');
}
function random_bytes($length) { return str_repeat('a', $length); }
function fopen($path, $mode) {
    $GLOBALS['events'][] = 'open';
    $GLOBALS['opens'][] = [$path, $mode, umask()];
    $GLOBALS['afterOpen'] = true;
    return $GLOBALS['handle'] = $GLOBALS['case'] === 'open-failed' ? false : \pmssTestingMemoryStreamCreate();
}
function pmssPathExistsOrLink($path) { return false; }
function unlink($path) { $GLOBALS['unlinks'][] = $path; return true; }
PHP
            .\pmssTestingMemoryStreamCloseSource('null', 'true', '"close"'), ['caseFailures', 'observe'], ['../lighttpd/userFileHandle.php']).'$checks = '.var_export($checks, true).';$cases = '.var_export(array_keys($cases), true).';'.FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
$oldUmask = umask(0022);
try {
    foreach (['existing', 'temporary'] as $kind) {
        foreach ($cases as $case) {
            $phase = in_array($case, $checks, true) ? $case : null;
            foreach (caseFailures($case, $phase) as $failure) {
                $GLOBALS['opens'] = []; $GLOBALS['unlinks'] = [];
                $GLOBALS['afterOpen'] = false; $GLOBALS['handle'] = null;
                $tmp = null;
                [$result, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\'.($kind === 'existing'
                    ? 'pmssUserFileOpenVerified' : 'pmssUserFileTempCreate'),
                    $kind === 'existing' ? ['/fixture/state', 'rbn'] : ['/fixture/state', &$tmp]);
                // Observe leaks and transferred ownership before the fixture releases either.
                $live = is_resource($GLOBALS['handle']);
                $rows[] = [$caught === $failure, $live, $live && $result === $GLOBALS['handle'],
                    $tmp, umask(), $GLOBALS['events'], $GLOBALS['opens'], $GLOBALS['unlinks']];
                \pmssTestingStreamLeaksClose([$GLOBALS['handle']]);
            }
        }
    }
} finally {
    umask($oldUmask);
}
PHP)));
    }
}
