<?php
/** Exercise pinned version-marker acquisition and cleanup without installing applications. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once dirname(__DIR__, 2).'/update/apps/remoteBinary.php';

class PinnedVersionMarkerSafetyTest extends TestCase
{
    public function testRegularMarkersKeepWhitespaceHardLinksAndBinarySymlinks(): void
    {
        $root = $this->pmssMakeTempDir('pmss-version-marker-');
        $binary = $this->pmssWriteFile($root.'/binary', 'binary');
        $marker = $this->pmssWriteFile($root.'/marker with spaces', " \t1.2.3\r\n");
        link($marker, $root.'/hardlink');
        symlink($binary, $root.'/binary-link');
        symlink($marker, $root.'/marker-link');
        foreach ([$marker, $root.'/hardlink'] as $path) {
            $this->assertTrue(\pmssPinnedRemoteVersionMatches($root.'/binary-link', $path, '1.2.3'));
            $this->assertFalse(\pmssPinnedRemoteVersionMatches($binary, $path, '1.2.4'));
        }
        foreach ([$root, $root.'/missing', $root.'/marker-link'] as $path) {
            $this->assertFalse(\pmssPinnedRemoteVersionMatches($binary, $path, ''));
        }
        $this->pmssWriteFile($marker, '');
        $this->assertTrue(\pmssPinnedRemoteVersionMatches($binary, $marker, ''));
    }

    public function testReadFailuresAndThrowablesNeverCertifyMarkersOrLeakStreams(): void
    {
        $cases = ['valid', 'mismatch', 'binary-missing', 'missing', 'fifo', 'device', 'symlink',
            'open-failed', 'stat-failed', 'inode-changed', 'device-changed', 'fifo-substituted',
            'read-failed', 'empty-read', 'short-read', 'long-read', 'close-failed'];
        foreach (['binary', 'stat', 'open', 'opened-stat', 'read', 'close'] as $phase) $cases[] = $phase.'-throw';
        $script = \PMSS\Testing\ProcessFixture\source('PinnedVersionMarkerFixture', ['caseFailures', 'observe', 'releaseThenObserve']).<<<'PHP'
function is_file($path) { return observe('binary', $GLOBALS['case'] !== 'binary-missing'); }
function lstat($path) {
    $stat = \pmssTestingFileMetadataSnapshot(['dev' => 1, 'ino' => 2, 'mode' => 0100644, 'size' => 7],
        $GLOBALS['case'], ['fifo' => 0010644, 'device' => 0020644, 'symlink' => 0120777]);
    return observe('stat', $stat);
}
function fopen($path, $mode) {
    observe('open', null);
    $GLOBALS['modes'][] = $mode;
    if ($GLOBALS['case'] === 'open-failed') return false;
    return $GLOBALS['handles'][] = pmssTestingMemoryStreamCreate(" 1.2.3\n");
}
function fstat($handle) {
    $stat = \pmssTestingFileMetadataOpened(['dev' => 1, 'ino' => 2, 'mode' => 0100644, 'size' => 7],
        $GLOBALS['case'], ['mode' => 0010644]);
    return observe('opened-stat', $stat);
}
function stream_get_contents($handle) {
    observe('read', null);
    if ($GLOBALS['case'] === 'read-failed') return false;
    if ($GLOBALS['case'] === 'empty-read') return '';
    if ($GLOBALS['case'] === 'short-read') return '1.2.3';
    return \stream_get_contents($handle).($GLOBALS['case'] === 'long-read' ? ' ' : '');
}
function fclose($handle) {
    return releaseThenObserve('close', $handle, $GLOBALS['case'] !== 'close-failed');
}
PHP;
        $script .= 'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';';
        // Inline the existing opener so real inode checks run against injected metadata.
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/filesystem.php', 'PinnedVersionMarkerFixture',
            ['filesystemStream.php', '../update/apps/remoteBinary.php']);
        $script .= '$cases = '.var_export($cases, true).';'.<<<'PHP'
$results = [];
foreach ($cases as $case) {
    foreach (caseFailures($case) as $failure) {
        [$matches, $caught, $live] = pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssPinnedRemoteVersionMatches',
            $GLOBALS['handles'], ['/fixture/binary', '/fixture/marker', $case === 'empty-read' ? '' : ($case === 'mismatch' ? '2.0' : '1.2.3')]);
        $results[] = [$matches, $caught === $failure, $live, $GLOBALS['events'], $GLOBALS['modes']];
    }
}
echo json_encode($results);
PHP;
        $rows = [];
        $trace = ['binary', 'stat', 'open', 'opened-stat', 'read', 'close'];
        $stop = ['binary-missing' => 1, 'missing' => 2, 'fifo' => 2, 'device' => 2, 'symlink' => 2,
            'open-failed' => 3, 'stat-failed' => 4, 'inode-changed' => 4, 'device-changed' => 4, 'fifo-substituted' => 4];
        foreach ($cases as $case) {
            $throws = substr($case, -6) === '-throw';
            $last = $throws ? array_search(substr($case, 0, -6), $trace, true) + 1 : ($stop[$case] ?? count($trace));
            $expected = array_slice($trace, 0, $last);
            // Only a completed open owns a stream that must close after an early stop.
            if ($last >= 4 && $last < count($trace)) $expected[] = 'close';
            array_push($rows, ...array_fill(0, $throws ? 2 : 1, [$throws ? null : $case === 'valid', true, 0, $expected,
                in_array('open', $expected, true) && $case !== 'open-throw' ? ['rbn'] : []]));
        }
        $this->assertSame($rows, $this->pmssRunInlinePhpJson($script));
    }
}
