<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once dirname(__DIR__, 2).'/update/apps/remoteBinary/artifact.php';

/** Exercise checksum acquisition without downloads or installation. */
class PinnedArtifactChecksumSafetyTest extends TestCase
{
    public function testRegularLinksAndEmptyFilesKeepTheirChecksums(): void
    {
        $root = $this->pmssMakeTempDir('pmss-checksum-safety-');
        $path = $this->pmssWriteFile($root.'/artifact with spaces', 'payload');
        link($path, $root.'/hardlink');
        symlink($path, $root.'/symlink');
        foreach ([$path, $root.'/hardlink', $root.'/symlink'] as $file) {
            $this->assertSame(hash('sha256', 'payload'), \pmssPinnedRemoteChecksum($file));
        }
        $this->pmssWriteFile($path, '');
        $this->assertSame(hash('sha256', ''), \pmssPinnedRemoteChecksum($path));
        $this->assertSame('', \pmssPinnedRemoteChecksum($root));
        $this->assertSame('', \pmssPinnedRemoteChecksum($root.'/missing'));
    }

    public function testAcquisitionFailuresAndThrowablesCloseEveryOpenedStream(): void
    {
        $cases = ['valid', 'missing', 'fifo', 'device', 'open-failed', 'stat-failed',
            'inode-changed', 'device-changed', 'fifo-substituted', 'read-failed', 'short-read', 'long-read'];
        foreach (['stat', 'open', 'opened-stat', 'read', 'close'] as $phase) $cases[] = $phase.'-throw';
        $script = \PMSS\Testing\ProcessFixture\source('PinnedArtifactChecksumFixture', ['caseFailures', 'observe', 'releaseThenObserve']).<<<'PHP'
function stat($path) {
    $stat = \pmssTestingFileMetadataSnapshot(['dev' => 1, 'ino' => 2, 'mode' => 0100644, 'size' => 7],
        $GLOBALS['case'], ['fifo' => 0010644, 'device' => 0020644]);
    return observe('stat', $stat);
}
function fopen($path, $mode) {
    observe('open', null);
    $GLOBALS['modes'][] = $mode;
    if ($GLOBALS['case'] === 'open-failed') return false;
    return $GLOBALS['handles'][] = pmssTestingMemoryStreamCreate('payload');
}
function fstat($handle) {
    $stat = \pmssTestingFileMetadataOpened(['dev' => 1, 'ino' => 2, 'mode' => 0100644, 'size' => 7],
        $GLOBALS['case'], ['mode' => 0010644]);
    return observe('opened-stat', $stat);
}
function hash_update_stream($hash, $handle) {
    observe('read', null);
    if ($GLOBALS['case'] === 'read-failed') return false;
    // Simulate short and excess byte counts without changing host files.
    return \hash_update_stream($hash, $handle, $GLOBALS['case'] === 'short-read' ? 3 : -1)
        + ($GLOBALS['case'] === 'long-read' ? 1 : 0);
}
function fclose($handle) { return releaseThenObserve('close', $handle, true); }
PHP;
        $script .= 'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';';
        // Exercise the shared inode matcher with injected fstat failures.
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/filesystem.php', 'PinnedArtifactChecksumFixture',
            ['filesystemStream.php', '../update/apps/remoteBinary/artifact.php']);
        $script .= '$cases = '.var_export($cases, true).';'.<<<'PHP'
$results = [];
foreach ($cases as $case) {
    foreach (caseFailures($case) as $failure) {
        [$checksum, $caught, $live] = pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssPinnedRemoteChecksum', $GLOBALS['handles'], ['/fixture/artifact']);
        $results[] = [$checksum, $caught === $failure, $live, $GLOBALS['events'], $GLOBALS['modes']];
    }
}
echo json_encode($results);
PHP;
        $rows = [];
        $trace = ['stat', 'open', 'opened-stat', 'read', 'close'];
        $stop = ['missing' => 1, 'fifo' => 1, 'device' => 1, 'open-failed' => 2,
            'stat-failed' => 3, 'inode-changed' => 3, 'device-changed' => 3, 'fifo-substituted' => 3];
        foreach ($cases as $case) {
            $throws = substr($case, -6) === '-throw';
            $last = $throws ? array_search(substr($case, 0, -6), $trace, true) + 1 : ($stop[$case] ?? count($trace));
            $expected = array_slice($trace, 0, $last);
            // Only a completed open owns a stream that must close after an early stop.
            if ($last >= 3 && $last < count($trace)) $expected[] = 'close';
            array_push($rows, ...array_fill(0, $throws ? 2 : 1,
                [$throws ? null : ($case === 'valid' ? hash('sha256', 'payload') : ''), true, 0, $expected,
                in_array('open', $expected, true) && $case !== 'open-throw' ? ['rbn'] : []]));
        }
        $this->assertSame($rows, $this->pmssRunInlinePhpJson($script));
    }
}
