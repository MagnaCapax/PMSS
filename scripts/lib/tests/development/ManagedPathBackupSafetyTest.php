<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';

/** Backup fault injection uses memory streams, without touching managed files. */
class ManagedPathBackupSafetyTest extends InputObservationTestCase
{
    public function testBackupClosesStreamsAndPreservesOutcomes(): void
    {
        $trace = ['entry-stat', 'open-source', 'match', 'open-target', 'stat', 'copy', 'close-target', 'close-source', 'chmod'];
        $backup = '/fixture/managed.conf.pmss-backup-stamp';
        $openWarning = '[WARN] Unable to open fixture config for backup at /fixture/managed.conf';
        $writeWarning = '[WARN] Unable to create fixture config backup at '.$backup;
        $cases = [
            'success' => [$backup, $trace, []],
            'source-unavailable' => ['', ['entry-stat', 'open-source'], [$openWarning]],
            'mismatch' => ['', ['entry-stat', 'open-source', 'match', 'close-source'], [$openWarning]],
            'target-unavailable' => ['', ['entry-stat', 'open-source', 'match', 'open-target', 'close-source'], [$writeWarning]],
        ];
        // Failed metadata closes both streams and removes the destination without reading source bytes.
        $cases['stat-failed'] = ['', ['entry-stat', 'open-source', 'match', 'open-target', 'stat',
            'close-target', 'close-source', 'unlink'], [$writeWarning]];
        foreach (['copy-failed', 'short-copy', 'close-failed', 'mode-failed'] as $case) {
            $cases[$case] = ['', array_merge(array_slice($trace, 0, $case === 'mode-failed' ? 9 : 8), ['unlink']), [$writeWarning]];
        }
        foreach (['entry-missing', 'entry-fifo', 'entry-symlink', 'entry-directory'] as $case) {
            $cases[$case] = ['', ['entry-stat'], [$openWarning]];
        }
        foreach (['inode-changed', 'device-changed', 'fifo-substituted'] as $case) {
            $cases[$case] = $cases['mismatch'];
        }
        // Neither the path snapshot nor a matched stream may coerce an unknown file type.
        $metadataCases = [];
        $snapshots = [[false, false], [null, false], ['invalid', false], [new \stdClass(), false],
            [[], false], [['mode' => null], false]];
        foreach ([false, true, '33184', 33184.0, [], new \stdClass(), 0, 0040755, 0010600, 0120777] as $mode) {
            $snapshots[] = [['mode' => $mode], false];
        }
        foreach ([0100000, 0100600, 0100777, 0104755] as $mode) $snapshots[] = [['mode' => $mode], true];
        foreach ($snapshots as $index => [$metadata, $allowed]) {
            foreach (['entry', 'opened'] as $stage) {
                $case = $stage.'-metadata-'.$index;
                $metadataCases[$case] = is_array($metadata) ? $metadata + ['dev' => 1, 'ino' => 2] : $metadata;
                $cases[$case] = $allowed ? $cases['success']
                    : ($stage === 'entry' ? $cases['entry-missing'] : $cases['mismatch']);
            }
        }
        foreach ($trace as $phase) {
            $events = array_slice($trace, 0, array_search($phase, $trace, true) + 1);
            if (in_array($phase, ['stat', 'copy'], true)) $events[] = 'close-target';
            if (in_array($phase, ['match', 'open-target', 'stat', 'copy', 'close-target'], true)) $events[] = 'close-source';
            // Copies created by this invocation are retired after both close attempts.
            if (in_array($phase, ['stat', 'copy', 'close-target', 'close-source', 'chmod'], true)) $events[] = 'unlink';
            $cases[$phase] = [null, $events, []];
        }
        $inputs = $expectedRows = [];
        foreach ($cases as $case => [$expected, $events, $logs]) {
            $inputs[$case] = $expected === null ? $case : null;
            $opens = [];
            foreach (['source' => ['/fixture/managed.conf', 'rbn'], 'target' => [$backup, 'xb']] as $role => $args) {
                if (in_array('open-'.$role, $events, true) && $case !== 'open-'.$role) $opens[] = $args;
            }
            $mode = in_array('chmod', $events, true) ? 0640 : null;
            $unlinks = in_array('unlink', $events, true) ? [$backup] : [];
            array_push($expectedRows, ...array_fill(0, $expected === null ? 2 : 1,
                [$case, $expected, true, 0, $events, $logs, $opens, $mode, $unlinks]));
        }
        $this->assertSame($expectedRows, $this->pmssRunInlinePhpJson(
            $this->pmssObservationLibraryFixture('ManagedBackupFixture', 'scripts/lib/update/managedPath.php', <<<'PHP'
// Keep path validation hermetic while exercising the real backup controller.
function is_dir($path) { return true; }
function is_link($path) { return false; }
function pmssUserFilePathIsSafe($path) { return true; }
function pmssRegularFilePathIsReadable($path) { return true; }
function pmssPathExistsOrLink($path) { return false; }
function lstat($path) {
    $stat = \pmssTestingFileMetadataSnapshot(['dev' => 1, 'ino' => 2, 'mode' => 0100640], $GLOBALS['case'],
        ['entry-fifo' => 0010640, 'entry-symlink' => 0120640, 'entry-directory' => 0040755], 'entry-missing');
    if (strpos($GLOBALS['case'], 'entry-metadata-') === 0) $stat = $GLOBALS['metadataCases'][$GLOBALS['case']];
    return observe('entry-stat', $stat);
}
function fopen($path, $mode) {
    $role = $mode === 'rbn' ? 'source' : 'target';
    observe('open-'.$role, null);
    $GLOBALS['opens'][] = [$path, $mode];
    return $GLOBALS['handles'][$role] = $GLOBALS['case'] === $role.'-unavailable'
        ? false : pmssTestingMemoryStreamCreate();
}
function pmssLockFileHandleMatchesPath($handle, $path, $pathStat = null, &$handleStat = null) {
    $handleStat = \pmssTestingFileMetadataOpened(['dev' => 1, 'ino' => 2, 'mode' => 0100640],
        $GLOBALS['case'], ['mode' => 0010640], null);
    if (strpos($GLOBALS['case'], 'opened-metadata-') === 0) $handleStat = $GLOBALS['metadataCases'][$GLOBALS['case']];
    return observe('match', $GLOBALS['case'] !== 'mismatch');
}
function fstat($handle) {
    return observe('stat', $GLOBALS['case'] === 'stat-failed' ? false : ['size' => 7, 'mode' => 0100640]);
}
function stream_copy_to_stream($source, $target) {
    return observe('copy', ['copy-failed' => false, 'short-copy' => 3][$GLOBALS['case']] ?? 7);
}
function fclose($handle) {
    $role = $handle === ($GLOBALS['handles']['target'] ?? null) ? 'target' : 'source';
    return releaseThenObserve('close-'.$role, $handle, $GLOBALS['case'] !== 'close-failed');
}
function chmod($path, $mode) {
    $GLOBALS['mode'] = $mode;
    return observe('chmod', $GLOBALS['case'] !== 'mode-failed');
}
function unlink($path) {
    $GLOBALS['events'][] = 'unlink';
    $GLOBALS['unlinks'][] = $path;
    return $GLOBALS['unlinkResult'];
}
PHP
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';',
            ['caseFailures', 'observe', 'releaseThenObserve'], ['managedPathWrite.php', 'managedPathBackup.php'])
            .'$metadataCases = '.var_export($metadataCases, true).';$inputs = '.var_export($inputs, true).';'
            .FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ($inputs as $case => $phase) {
    foreach (caseFailures($case, $phase) as $failure) {
        $GLOBALS['opens'] = []; $GLOBALS['mode'] = null;
        $GLOBALS['unlinks'] = [];
        // Failed best-effort removal must also preserve the original throwable.
        $GLOBALS['unlinkResult'] = !($failure instanceof \Error);
        $logs = [];
        [$result, $caught, $live] = pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssCreateManagedPathBackup',
            $GLOBALS['handles'], ['/fixture/managed.conf', 'fixture config', static function ($line) use (&$logs) { $logs[] = $line; }, 'stamp']);
        $rows[] = [$case, $result, $caught === $failure, $live, $GLOBALS['events'], $logs,
            $GLOBALS['opens'], $GLOBALS['mode'], $GLOBALS['unlinks']];
    }
}
PHP)));
    }
}
