<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CaseRowsTestCase.php';
require_once __DIR__.'/../../testing/streamFixture.php';
require_once dirname(__DIR__, 2).'/update/apps/remoteBinary/artifact.php';

/** Exercise checksum acquisition without downloads or installation. */
class PinnedArtifactChecksumSafetyTest extends CaseRowsTestCase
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
        $rows = $scenarios = [];
        $trace = ['stat', 'open', 'opened-stat', 'read', 'close'];
        $stop = ['missing' => 1, 'fifo' => 1, 'device' => 1, 'open-failed' => 2,
            'stat-failed' => 3, 'inode-changed' => 3, 'device-changed' => 3, 'fifo-substituted' => 3];
        foreach ($cases as $case) {
            $throws = substr($case, -6) === '-throw';
            $last = $throws ? array_search(substr($case, 0, -6), $trace, true) + 1 : ($stop[$case] ?? count($trace));
            $expected = array_slice($trace, 0, $last);
            // Only a completed open owns a stream that must close after an early stop.
            $cleanupLater = $last >= 3 && $last < count($trace);
            if ($cleanupLater) $expected[] = 'close';
            $scenarios[] = [$case, array_slice($trace, $last), $cleanupLater];
            for ($family = 0; $family < ($throws ? 2 : 1); ++$family) {
                foreach ([false, true, true] as $pending) {
                    // A reached finally-close fault supersedes the earlier refusal or throwable.
                    $rows[] = [[$throws || ($cleanupLater && $pending) ? null
                        : ($case === 'valid' ? hash('sha256', 'payload') : ''), true, 0, $expected,
                        in_array('open', $expected, true) && $case !== 'open-throw' ? ['rbn'] : []],
                        [hash('sha256', 'payload'), true, 0, $trace, ['rbn']]];
                }
            }
        }
        // Exercise the shared inode matcher with injected fstat failures.
        $this->assertSame($rows, $this->pmssRunCaseRowsFixture($this->pmssObservationLibraryFixture('PinnedArtifactChecksumFixture',
            'scripts/lib/runtime/filesystem.php', <<<'PHP'
function stat($path) {
    $stat = \pmssTestingFileMetadataSnapshot(['dev' => 1, 'ino' => 2, 'mode' => 0100644, 'size' => 7],
        $GLOBALS['case'], ['fifo' => 0010644, 'device' => 0020644]);
    return observe('stat', $stat);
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
PHP
            .\pmssTestingMemoryStreamOpenSource('observe("open", null); $GLOBALS["modes"][] = $mode; '
                .'if ($GLOBALS["case"] === "open-failed") return false;', '$GLOBALS["handles"][]', '"payload"')
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';',
            ['caseFailures', 'observe', 'releaseThenObserve'], ['filesystemStream.php', '../update/apps/remoteBinary/artifact.php'])
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/processFailureFixture.php', true).';', $scenarios, <<<'PHP'
    [$name, $later, $cleanupLater] = $case;
    foreach (caseFailures($name) as $failure) {
        foreach (\pmssTestingFaults('pending checksum boundary', true) as $pending) {
            $case = $name; $faults = array_fill_keys($later, $pending);
            if ($failure !== null) $faults[$phase] = $failure;
            $events = $handles = $modes = [];
            [$checksum, $caught, $live] = pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssPinnedRemoteChecksum', $handles, ['/fixture/artifact']);
            $before = [$checksum, $caught === ($cleanupLater && $pending !== null ? $pending : $failure), $live, $events, $modes];
            // A fresh acquisition must work after every refusal, primary fault and cleanup fault.
            $case = 'valid'; $faults = $events = $handles = $modes = [];
            [$checksum, $caught, $live] = pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssPinnedRemoteChecksum', $handles, ['/fixture/artifact']);
            $rows[] = [$before, [$checksum, $caught === null, $live, $events, $modes]];
        }
    }
PHP));
    }
}
