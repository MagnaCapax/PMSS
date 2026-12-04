<?php
/** Verify backup metadata and both close results before publication or managed-file replacement. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once __DIR__.'/../../testing/inputFixture.php';

class ManagedPathBackupCloseSafetyTest extends TestCase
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
        $script = \PMSS\Testing\ProcessFixture\source('ManagedBackupCloseFixture', ['releaseThenObserve']).<<<'PHP'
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
    $GLOBALS['events'][] = 'copy';
    return $GLOBALS['snapshot']['size'];
}
function fclose($handle) {
    $role = $handle === $GLOBALS['handles']['target'] ? 'target' : 'source';
    return releaseThenObserve('close-'.$role, $handle, $GLOBALS[$role.'Closed']);
}
function chmod($path, $mode) { $GLOBALS['events'][] = ['chmod', $mode]; return true; }
function unlink($path) { $GLOBALS['events'][] = ['unlink', $path]; return true; }
function date($format) { return 'stamp'; }
function pmssWriteManagedPathFile($path, $contents, $label, $logger, $owner, $group, $mode, $failure) {
    $GLOBALS['events'][] = ['write', $path, $contents, $mode];
    return true;
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/update/managedPathBackup.php', 'ManagedBackupCloseFixture');
        $script .= '$snapshots = '.var_export($snapshots, true).';';
        $script .= <<<'PHP'
$rows = [];
foreach (['backup', 'write'] as $operation) {
    foreach ($snapshots as [$snapshot]) {
        foreach ([true, false] as $sourceClosed) {
            foreach ([true, false] as $targetClosed) {
                $GLOBALS['snapshot'] = $snapshot;
                $GLOBALS['sourceClosed'] = $sourceClosed; $GLOBALS['targetClosed'] = $targetClosed;
                $GLOBALS['handles'] = []; $GLOBALS['events'] = []; $logs = [];
                $logger = static function ($line) use (&$logs) { $logs[] = $line; };
                $arguments = $operation === 'backup'
                    ? ['/fixture/managed.conf', 'fixture config', $logger, 'stamp']
                    : ['/fixture/managed.conf', ['after'], 'fixture config', $logger];
                [$result, $caught, $live] = pmssTestingStreamOperationCapture(__NAMESPACE__.'\\'.($operation === 'backup'
                    ? 'pmssCreateManagedPathBackup' : 'pmssWriteManagedPathFileWithBackup'), $GLOBALS['handles'], $arguments);
                $rows[] = [$result, $caught === null, $live, $GLOBALS['events'], $logs];
            }
        }
    }
}
echo json_encode($rows);
PHP;
        $backup = '/fixture/managed.conf.pmss-backup-stamp';
        $expected = [];
        foreach (['backup', 'write'] as $operation) {
            foreach ($snapshots as [$snapshot, $copyAllowed]) {
                foreach ([true, false] as $sourceClosed) {
                    foreach ([true, false] as $targetClosed) {
                        $success = $copyAllowed && $sourceClosed && $targetClosed;
                        $events = $copyAllowed ? ['copy'] : [];
                        $events = array_merge($events, ['close-target', 'close-source', $success ? ['chmod', 0640] : ['unlink', $backup]]);
                        $logs = $success ? [] : ['[WARN] Unable to create fixture config backup at '.$backup];
                        if ($operation === 'write') {
                            if ($success) $events[] = ['write', '/fixture/managed.conf', 'after'.PHP_EOL, 0644];
                            else $logs[] = '[WARN] Failed writing updated /fixture/managed.conf';
                        }
                        $expected[] = [$operation === 'write' ? $success : ($success ? $backup : ''), true, 0, $events, $logs];
                    }
                }
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }
}
