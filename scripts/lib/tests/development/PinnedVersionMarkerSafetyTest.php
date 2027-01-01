<?php
/** Exercise pinned version-marker acquisition and cleanup without installing applications. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CaseRowsTestCase.php';
require_once __DIR__.'/../../testing/streamFixture.php';
require_once dirname(__DIR__, 2).'/update/apps/remoteBinary.php';

class PinnedVersionMarkerSafetyTest extends CaseRowsTestCase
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
        $rows = $scenarios = [];
        $trace = ['binary', 'stat', 'open', 'opened-stat', 'read', 'close'];
        $stop = ['binary-missing' => 1, 'missing' => 2, 'fifo' => 2, 'device' => 2, 'symlink' => 2,
            'open-failed' => 3, 'stat-failed' => 4, 'inode-changed' => 4, 'device-changed' => 4, 'fifo-substituted' => 4];
        foreach ($cases as $case) {
            $throws = substr($case, -6) === '-throw';
            $last = $throws ? array_search(substr($case, 0, -6), $trace, true) + 1 : ($stop[$case] ?? count($trace));
            $expected = array_slice($trace, 0, $last);
            // Only a completed open owns a stream that must close after an early stop.
            $cleanupLater = $last >= 4 && $last < count($trace);
            if ($cleanupLater) $expected[] = 'close';
            $scenarios[] = [$case, array_slice($trace, $last), $cleanupLater];
            for ($family = 0; $family < ($throws ? 2 : 1); ++$family) {
                foreach ([false, true, true] as $pending) {
                    // A reached finally-close fault supersedes the earlier refusal or throwable.
                    $rows[] = [[$throws || ($cleanupLater && $pending) ? null : $case === 'valid', true, 0, $expected,
                        in_array('open', $expected, true) && $case !== 'open-throw' ? ['rbn'] : []],
                        [true, true, 0, $trace, ['rbn']]];
                }
            }
        }
        // Inline the existing opener so real inode checks run against injected metadata.
        $this->assertSame($rows, $this->pmssRunCaseRowsFixture(
            $this->pmssObservationLibraryFixture('PinnedVersionMarkerFixture', 'scripts/lib/runtime/filesystem.php', <<<'PHP'
function is_file($path) { return observe('binary', $GLOBALS['case'] !== 'binary-missing'); }
function lstat($path) {
    $stat = \pmssTestingFileMetadataSnapshot(['dev' => 1, 'ino' => 2, 'mode' => 0100644, 'size' => 7],
        $GLOBALS['case'], ['fifo' => 0010644, 'device' => 0020644, 'symlink' => 0120777]);
    return observe('stat', $stat);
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
PHP
            .\pmssTestingMemoryStreamOpenSource('observe("open", null); $GLOBALS["modes"][] = $mode; '
                .'if ($GLOBALS["case"] === "open-failed") return false;', '$GLOBALS["handles"][]', '" 1.2.3\n"')
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';',
            ['caseFailures', 'observe', 'releaseThenObserve'], ['filesystemStream.php', '../update/apps/remoteBinary.php'])
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/processFailureFixture.php', true).';', $scenarios, <<<'PHP'
    [$name, $later, $cleanupLater] = $case;
    foreach (caseFailures($name) as $failure) {
        foreach (\pmssTestingFaults('pending marker boundary', true) as $pending) {
            $case = $name; $faults = array_fill_keys($later, $pending);
            if ($failure !== null) $faults[$phase] = $failure;
            $events = $handles = $modes = [];
            [$matches, $caught, $live] = pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssPinnedRemoteVersionMatches',
                $handles, ['/fixture/binary', '/fixture/marker', $case === 'empty-read' ? '' : ($case === 'mismatch' ? '2.0' : '1.2.3')]);
            $before = [$matches, $caught === ($cleanupLater && $pending !== null ? $pending : $failure), $live, $events, $modes];
            // A fresh acquisition must work after every refusal, primary fault and cleanup fault.
            $case = 'valid'; $faults = $events = $handles = $modes = [];
            [$matches, $caught, $live] = pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssPinnedRemoteVersionMatches',
                $handles, ['/fixture/binary', '/fixture/marker', '1.2.3']);
            $rows[] = [$before, [$matches, $caught === null, $live, $events, $modes]];
        }
    }
PHP));
    }
}
