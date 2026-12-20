<?php
/** Verify backup metadata, close and permission results before publication or managed-file replacement. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/outputFixture.php';
require_once __DIR__.'/../../testing/inputFixture.php';

class ManagedPathBackupCloseSafetyTest extends InputObservationTestCase
{
    public function testCloseFailuresCannotAuthorizeBackupOrReplacement(): void
    {
        // Pair each observation with whether it may authorize the copy, independently of closes.
        $snapshots = [[['size' => 0, 'mode' => 0100640], true],
            [['size' => 7, 'mode' => 0100640], true], [['size' => 4096, 'mode' => 0100640], true],
            [false, false], [[], false], [['mode' => 0100640], false], [['size' => 7], false]];
        foreach (\pmssTestingFieldMutations(['size' => 7, 'mode' => 0100640], ['size', 'mode'],
            [null, false, true, '7', 7.0, [], ['invalid']]) as [, $snapshot]) $snapshots[] = [$snapshot, false];
        $snapshots[] = [['size' => -1, 'mode' => 0100640], false];
        // A successful earlier inode check cannot certify the fresh fstat file type.
        foreach ([0, 7] as $size) {
            foreach ([0, 0000640, 0010640, 0020640, 0040640, 0060640, 0120640, 0140640] as $mode) {
                $snapshots[] = [['size' => $size, 'mode' => $mode], false];
            }
            // Regular files retain empty-copy handling and permission masking, including special bits.
            foreach ([0100000, 0100600, 0100777, 0104640, 0102640, 0101640] as $mode) {
                $snapshots[] = [['size' => $size, 'mode' => $mode], true];
            }
        }
        $observations = [];
        foreach ($snapshots as [$snapshot, $copyAllowed]) {
            foreach ([true, false] as $sourceClosed) {
                foreach ([true, false] as $targetClosed) {
                    $observations[] = [$snapshot, $copyAllowed, $sourceClosed, $targetClosed, true];
                }
            }
        }
        // Isolate each native-boolean boundary, including truthy values that cannot prove success.
        foreach (\pmssTestingFieldMutations(['sourceClosed' => true, 'targetClosed' => true, 'modeSet' => true],
            ['sourceClosed', 'targetClosed', 'modeSet'],
            [false, null, 0, 1, -1, 0.0, 1.0, '', '0', '1', 'true', [], ['invalid'], new \stdClass()]) as [, $results]) {
            $observations[] = array_merge([['size' => 7, 'mode' => 0100640], true], array_values($results));
        }
        $backup = '/fixture/managed.conf.pmss-backup-stamp';
        $cases = $expected = [];
        foreach (['backup', 'write'] as $operation) {
            foreach ($observations as [$snapshot, $copyAllowed, $sourceClosed, $targetClosed, $modeSet]) {
                $cases[] = [$operation, $snapshot, $sourceClosed, $targetClosed, $modeSet];
                $closed = $copyAllowed && $sourceClosed === true && $targetClosed === true;
                $success = $closed && $modeSet === true;
                $events = $copyAllowed ? ['copy'] : [];
                $events = array_merge($events, ['close-target', 'close-source']);
                if ($closed) $events[] = ['chmod', $snapshot['mode'] & 0777];
                if (!$success) $events[] = ['unlink', $backup];
                $logs = $success ? [] : ['[WARN] Unable to create fixture config backup at '.$backup];
                if ($operation === 'write') {
                    if ($success) $events[] = ['write', '/fixture/managed.conf', 'after'.PHP_EOL, 0644];
                    else $logs[] = '[WARN] Failed writing updated /fixture/managed.conf';
                }
                $expected[] = [$operation === 'write' ? $success : ($success ? $backup : ''), true, 0, $events, $logs];
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson(
            $this->pmssObservationLibraryFixture('ManagedBackupCloseFixture', 'scripts/lib/update/managedPathBackup.php',
                'require_once '.var_export(dirname(__DIR__, 2).'/runtime/filesystemStream.php', true).';'.<<<'PHP'
// Acquisition and copying are isolated; only real memory streams are opened.
function pmssManagedPathIsSafe($path, $label, $logger) { return true; }
function clearstatcache($all, $path) {}
function pmssRegularFilePathIsReadable($path) { return true; }
function pmssPathExistsOrLink($path) { return false; }
function file_exists($path) { return true; }
function lstat($path) { return ['dev' => 1, 'ino' => 2, 'mode' => 0100640]; }
function pmssLockFileHandleMatchesPath($handle, $path, $entry, &$opened) {
    $opened = lstat($path);
    return true;
}
function pmssFilesystemStatSameInode($entry, $opened) { return true; }
function fopen($path, $mode) {
    return $GLOBALS['handles'][$mode === 'rbn' ? 'source' : 'target'] = pmssTestingMemoryStreamCreate();
}
function fstat($handle) { return $GLOBALS['snapshot']; }
function stream_copy_to_stream($source, $target) {
    return observe('copy', $GLOBALS['snapshot']['size']);
}
function fclose($handle) {
    $role = $handle === $GLOBALS['handles']['target'] ? 'target' : 'source';
    return releaseThenObserve('close-'.$role, $handle, $GLOBALS[$role.'Closed']);
}
function chmod($path, $mode) { return observe(['chmod', $mode], $GLOBALS['modeSet'], 'chmod'); }
function unlink($path) { return observe(['unlink', $path], true, 'unlink'); }
function date($format) { return 'stamp'; }
function pmssWriteManagedPathFile($path, $contents, $label, $logger, $owner, $group, $mode, $failure) {
    return observe(['write', $path, $contents, $mode], true, 'write');
}
PHP, ['observe', 'releaseThenObserve', 'operationObserve'])
            .\pmssTestingCaseRowsSource($cases, <<<'PHP'
    [$operation, $snapshot, $sourceClosed, $targetClosed, $modeSet] = $case;
    $GLOBALS['handles'] = []; $logs = [];
    $logger = static function ($line) use (&$logs) { $logs[] = $line; };
    $arguments = $operation === 'backup'
        ? ['/fixture/managed.conf', 'fixture config', $logger, 'stamp']
        : ['/fixture/managed.conf', ['after'], 'fixture config', $logger];
    [[$result, $caught, $live], $events] = operationObserve('pmssTestingStreamOperationCapture',
        [__NAMESPACE__.'\\'.($operation === 'backup' ? 'pmssCreateManagedPathBackup' : 'pmssWriteManagedPathFileWithBackup'),
            &$GLOBALS['handles'], $arguments]);
    $rows[] = [$result, $caught === null, $live, $events, $logs];
PHP)));
    }
}
