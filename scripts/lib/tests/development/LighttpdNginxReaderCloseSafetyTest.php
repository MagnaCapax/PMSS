<?php
/** Guard nginx watchdog cursor publication and recovery actions after stream observation failures. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/lighttpd/watchdogNginxLogReader.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

class LighttpdNginxReaderCloseSafetyTest extends TestCase
{
    /** Invalid log sizes cannot reach state loading, cursor selection or recovery decisions. */
    public function testMalformedLogSizesPreserveStateAndCloseBeforeReading(): void
    {
        $cases = [];
        foreach (['failure', 'healthy', 'partial', 'baseline', 'rotation', 'empty', 'escalation'] as $mode) {
            foreach ([null, false, true, -1, PHP_INT_MIN, 0.0, 1.5, INF, NAN, '', '0', '12', [], [1]] as $value) {
                $cases[] = [$mode, true, [], null, ['size' => $value]];
            }
            $cases[] = [$mode, true, [], null, ['size-absent' => true]];
        }
        $this->assertSame(array_fill(0, count($cases), [[], true, false, ['close'], []]),
            array_map(static function ($row) { return array_slice($row, 0, 5); }, $this->observe($cases)));
    }

    /** Malformed stream results cannot authorize publication, even after valid failure evidence. */
    public function testMalformedReadEofAndPositionResultsPreserveStateAndCloseTheStream(): void
    {
        $cases = [];
        foreach ([
            'read' => [null, true, 0, 1, 1.5, '', [], ['line']],
            'eof' => [null, false, 0, 1, 1.5, '', '1', [], ['eof']],
            'tell' => [null, false, true, -1, -PHP_INT_MAX, 0.0, 1.5, '0', [], [1]],
        ] as $phase => $values) {
            foreach ($values as $value) $cases[] = ['failure', true, [], null, [$phase => $value]];
        }
        $this->assertSame(array_fill(0, count($cases), [[], true, false, [], 'close', false]),
            array_map(static function ($row) {
                [$result, $identity, $live, $events, $published] = $row;
                return [$result, $identity, $live, $published, end($events), in_array('advance', $events, true)];
            }, $this->observe($cases)));
    }

    /** A failed close must preserve the cursor even at either recovery threshold or first-run EOF. */
    public function testFailedClosureCannotPublishStateOrReturnRecoveryActions(): void
    {
        $cases = [];
        foreach (['failure', 'healthy', 'partial', 'baseline', 'rotation', 'empty', 'escalation'] as $mode) {
            foreach ([false, null, 0, 1, '1'] as $close) $cases[] = [$mode, $close, [], null];
        }
        $this->assertSame(array_fill(0, count($cases), [[], true, false, [], 'close', false]),
            array_map(static function ($row) {
                [$result, $identity, $live, $events, $published] = $row;
                return [$result, $identity, $live, $published, end($events), in_array('advance', $events, true)];
            }, $this->observe($cases)));
    }

    /** Valid completion retains restart/escalation decisions, healthy resets and partial-line cursors. */
    public function testSuccessfulClosureKeepsActionsAndPersistedFieldOrder(): void
    {
        $modes = ['failure', 'healthy', 'partial', 'baseline', 'rotation', 'empty', 'escalation'];
        $rows = $this->observe(array_map(static function ($mode) { return [$mode, true, [], null]; }, $modes));
        foreach ($modes as $index => $mode) {
            [$result, $identity, $live, $events, $published, $lineLength] = $rows[$index];
            $action = $mode === 'escalation' ? 'reconfigure'
                : (in_array($mode, ['failure', 'partial', 'rotation'], true) ? 'restart' : null);
            $stage = $action === 'reconfigure' ? 2 : ($action === 'restart' ? 1 : 0);
            $this->assertSame($action === null ? [] : ['fixtur01' => $action], $result);
            $this->assertSame([true, false, ['close', 'advance', 'write']],
                [$identity, $live, array_slice($events, -3)]);
            $this->assertSame([['/fixture/state.json', ['device' => 1, 'inode' => 2,
                'offset' => $mode === 'empty' ? 0 : $lineLength,
                'users' => ['fixtur01' => ['failureCycles' => $mode === 'empty' ? 2 : 0,
                    'recoveryStage' => $stage]]], 0600]], $published);
        }
    }

    /** Both throwable families retain identity; close faults supersede earlier faults as in finally. */
    public function testReadAndCloseFaultsRetainCleanupAndThrowablePrecedence(): void
    {
        $cases = [];
        foreach ([\RuntimeException::class, \Error::class] as $kind) {
            foreach ([['state'], ['read'], ['tell'], ['close'], ['read', 'close']] as $faults) {
                foreach ([true, false] as $close) $cases[] = ['failure', $close, $faults, $kind];
            }
        }
        $this->assertSame(array_fill(0, count($cases), [null, true, false, [], 'close']),
            array_map(static function ($row) {
                [$result, $identity, $live, $events, $published] = $row;
                return [$result, $identity, $live, $published, end($events)];
            }, $this->observe($cases)));
    }

    /** Intercept scripts/lib/lighttpd/watchdogNginxLogReader.php without log paths or service operations. */
    private function observe(array $cases): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('NginxReaderCloseFixture',
            ['caseStart', 'observe', 'releaseThenObserve', 'operationTrace']).<<<'PHP'
function pmssRegularFilePathIsReadable($path) { return true; }
function pmssPathTargetIsSafe($path, $links, $missing) { return true; }
function pmssRegularFileOpenVerified($path, $entry, &$metadata) {
    $metadata = ['dev' => 1, 'ino' => 2, 'size' => result('size', strlen($GLOBALS['text']))];
    if (isset($GLOBALS['results']['size-absent'])) unset($metadata['size']);
    return $GLOBALS['handles'][] = \pmssTestingMemoryStreamCreate($GLOBALS['text']);
}
function pmssJsonFileReadAssoc($path, $safe) { return observe('state', $GLOBALS['state']); }
function result($phase, $native) {
    return array_key_exists($phase, $GLOBALS['results']) ? $GLOBALS['results'][$phase] : $native;
}
function fgets($handle) { observe('read'); return result('read', \fgets($handle)); }
function feof($handle) { return result('eof', \feof($handle)); }
function ftell($handle) { return observe('tell', result('tell', \ftell($handle))); }
function fclose($handle) { return releaseThenObserve('close', $handle, $GLOBALS['closeResult']); }
function pmssLighttpdWatchdogNginxStateAdvance($state, $events, $users) {
    observe('advance');
    return \pmssLighttpdWatchdogNginxStateAdvance($state, $events, $users);
}
function pmssAtomicJsonFileWrite($path, $state, $mode) {
    observe('write');
    $GLOBALS['published'][] = [$path, $state, $mode];
    return true;
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/lighttpd/watchdogNginxLogReader.php', 'NginxReaderCloseFixture');
        $script .= '$cases = '.var_export($cases, true).';'.<<<'PHP'
\PMSS\Testing\ProcessFixture\warningsThrow();
$rows = [];
foreach ($cases as $case) {
    [$mode, $closeResult, $faults, $kind] = $case;
    caseStart($faults, $kind);
    $GLOBALS['results'] = $case[4] ?? [];
    $line = 'fixture pmss_status="502" pmss_upstream_addr="127.0.0.1:25000"'
        .' pmss_upstream_status="502" pmss_upstream_header_time="'.($mode === 'healthy' ? '0.003' : '-')."\"\n";
    $GLOBALS['text'] = $mode === 'empty' ? '' : $line.($mode === 'partial' ? 'incomplete' : '');
    $GLOBALS['state'] = $mode === 'baseline' ? null : ['device' => 1,
        'inode' => $mode === 'rotation' ? 99 : 2, 'offset' => 0,
        'users' => ['fixtur01' => ['failureCycles' => 2, 'recoveryStage' => $mode === 'escalation' ? 1 : 0]]];
    $GLOBALS['published'] = [];
    $GLOBALS['closeResult'] = $closeResult;
    $rows[] = array_merge(operationTrace(__NAMESPACE__.'\pmssLighttpdWatchdogNginxActionsRead',
        ['/fixture/access.log', '/fixture/state.json', [25000 => 'fixtur01']]), [$GLOBALS['published'], strlen($line)]);
}
restore_error_handler();
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }
}
