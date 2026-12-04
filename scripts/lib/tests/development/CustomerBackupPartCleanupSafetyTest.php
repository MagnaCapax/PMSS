<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

/** Unpublished parts in etc/skel/www/scriptsIncBackup.php are cleaned after thrown I/O. */
class CustomerBackupPartCleanupSafetyTest extends TestCase
{
    public function testUnpublishedPartsAreRemovedAfterStreamCleanupAndPublishedArchivesStayAlone(): void
    {
        $start = ['open', 'mode', 'pipe', 'copy', 'close', 'reap'];
        $publish = array_merge($start, ['exists', 'rename']);
        $verified = array_merge($publish, ['published-mode', 'stat', 'size', 'file', 'link']);
        // Exact traces pin nested cleanup precedence and the publication ownership boundary.
        $cases = [
            'ok' => $verified,
            'open-false' => ['open'],
            'mode' => ['open', 'mode', 'close', 'unlink'],
            'pipe' => ['open', 'mode', 'pipe', 'close', 'unlink'],
            'pipe-false' => ['open', 'mode', 'pipe', 'close', 'unlink'],
            'copy' => array_merge($start, ['unlink']),
            'copy-false' => array_merge($start, ['unlink']),
            'close' => array_merge($start, ['unlink']),
            'reap' => array_merge($start, ['unlink']),
            'copy+close+reap' => array_merge($start, ['unlink']),
            'copy+unlink' => array_merge($start, ['unlink']),
            'close+reap+unlink' => array_merge($start, ['unlink']),
            'exists' => array_merge($start, ['exists', 'unlink']),
            'rename' => array_merge($publish, ['unlink']),
            'rename-false' => array_merge($publish, ['unlink']),
            'rename-false+unlink' => array_merge($publish, ['unlink']),
            'published-mode' => array_merge($publish, ['published-mode']),
            'stat' => array_merge($publish, ['published-mode', 'stat']),
            'size' => array_merge($publish, ['published-mode', 'stat', 'size']),
            'file' => array_slice($verified, 0, -1),
            'link' => $verified,
        ];
        $script = \PMSS\Testing\ProcessFixture\source('CustomerBackupPartCleanupFixture', ['caseObserve', 'caseKinds', 'caseFaultKeys']).<<<'PHP'
function function_exists($name) { return false; }
// Only memory streams are real; no archive process or filesystem mutation is performed.
function fopen($path, $mode) {
    $GLOBALS['opened'] = [$path, $mode];
    return caseObserve('open') === false ? false : ($GLOBALS['out'] = \pmssTestingMemoryStreamCreate());
}
function chmod($path, $mode) { return caseObserve(substr($path, -5) === '.part' ? 'mode' : 'published-mode'); }
function popen($command, $mode) {
    return caseObserve('pipe') === false ? false : ($GLOBALS['pipe'] = \pmssTestingMemoryStreamCreate());
}
function stream_copy_to_stream($in, $out) { return caseObserve('copy', 42); }
function fclose($handle) { \fclose($handle); return caseObserve('close'); }
function pclose($handle) { \fclose($handle); return caseObserve('reap', 0); }
function file_exists($path) { return caseObserve('exists', false); }
function rename($source, $target) { return caseObserve('rename'); }
function clearstatcache($real, $path) { caseObserve('stat'); }
function filesize($path) { return caseObserve('size', 42); }
function is_file($path) { return caseObserve('file'); }
function is_link($path) { return caseObserve('link', false); }
function unlink($path) { $GLOBALS['removed'][] = $path; return caseObserve('unlink'); }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('etc/skel/www/scriptsIncBackup.php', 'CustomerBackupPartCleanupFixture');
        $script .= '$cases = '.var_export(array_keys($cases), true).';';
        $script .= <<<'PHP'
$rows = [];
foreach ($cases as $case) {
    foreach ([true, false] as $scheduled) {
        if (!$scheduled && in_array($case, ['mode', 'exists', 'published-mode', 'stat', 'size', 'file', 'link'], true)) continue;
        foreach (caseKinds(caseFaultKeys($case, ['ok'])) as $kind) {
            $GLOBALS['case'] = $case;
            $GLOBALS['removed'] = []; $GLOBALS['out'] = $GLOBALS['pipe'] = null;
            $size = null;
            [$result, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\pmssCustomerBackupArchiveWrite',
                ['fixture-command', '/fixture/archive', $scheduled, &$size]);
            $rows[] = [$case, $scheduled, $result, $caught === ($GLOBALS['faults'] === [] ? null : end($GLOBALS['faults'])),
                $GLOBALS['events'], $GLOBALS['removed'], $GLOBALS['opened'], $size,
                is_resource($GLOBALS['out']), is_resource($GLOBALS['pipe'])];
        }
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($cases as $case => $trace) foreach ([true, false] as $scheduled) {
            if (!$scheduled && in_array($case, ['mode', 'exists', 'published-mode', 'stat', 'size', 'file', 'link'], true)) continue;
            $events = $scheduled ? $trace : array_values(array_diff($trace,
                ['mode', 'exists', 'published-mode', 'stat', 'size', 'file', 'link']));
            $error = $case === 'ok' ? '' : null;
            if ($case === 'open-false') $error = $scheduled ? 'Could not create the backup archive file.' : 'Could not create the pre-restore snapshot file.';
            if ($case === 'pipe-false') $error = $scheduled ? 'Could not start the backup archive process.' : 'Could not start the pre-restore snapshot.';
            if (in_array($case, ['copy-false', 'rename-false'], true)) $error = $scheduled ? 'Backup archive creation failed.' : 'Pre-restore snapshot failed; restore aborted.';
            array_push($expected, ...array_fill(0, 2, [$case, $scheduled, $error, true, $events,
                in_array('unlink', $events, true) ? ['/fixture/archive.part'] : [],
                ['/fixture/archive.part', $scheduled ? 'xb' : 'wb'],
                $scheduled && in_array($case, ['ok', 'file', 'link'], true) ? 42 : null, false, false]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }
}
