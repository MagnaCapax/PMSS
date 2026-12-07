<?php
/** Guard saved nginx watchdog cursor and recovery fields before coercion and seeking. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/lighttpd/watchdogNginxLogReader.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

class LighttpdNginxCursorInputSafetyTest extends TestCase
{
    /** A complete malformed cursor must not consume evidence or authorize recovery. */
    public function testMalformedCursorFieldsCloseWithoutSeekingReadingOrPublishing(): void
    {
        $cases = [];
        foreach (['device', 'inode', 'offset', 'failureCycles', 'recoveryStage'] as $field) {
            foreach ([false, true, 0.0, 1.5, INF, NAN, '', '0', '1', '2garbage', "1\0", [], [1], ['value' => 1]] as $value) {
                $cases[] = [$field, $value];
            }
            foreach (['object', 'resource'] as $kind) $cases[] = [$field, null, $kind];
        }
        foreach ($this->observe($cases) as $index => $row) {
            $this->assertSame([[], ['state', 'close'], [], false], $row, 'case '.$index);
        }
    }

    /** Native counters retain clamping and escalation; missing/null fields retain zero defaults. */
    public function testNativeAndIncompleteRecoveryCountersKeepTheirDecisions(): void
    {
        $cases = [
            [['failureCycles', 0], [1, 0, null]], [['failureCycles', 1], [2, 0, null]],
            [['failureCycles', 2], [0, 1, 'restart']], [['failureCycles', -1], [1, 0, null]],
            [['failureCycles', PHP_INT_MAX], [0, 1, 'restart']],
            [['failureCycles', PHP_INT_MIN], [1, 0, null]],
            [['failureCycles', null], [1, 0, null]], [['failureCycles', 0, 'missing'], [1, 0, null]],
            [['recoveryStage', -1], [0, 1, 'restart']], [['recoveryStage', 0], [0, 1, 'restart']],
            [['recoveryStage', 1], [0, 2, 'reconfigure']], [['recoveryStage', 2], [0, 2, null]],
            [['recoveryStage', PHP_INT_MAX], [0, 2, null]],
            [['recoveryStage', PHP_INT_MIN], [0, 1, 'restart']],
            [['recoveryStage', null], [0, 1, 'restart']], [['recoveryStage', 0, 'missing'], [0, 1, 'restart']],
            // First-run baselining discards old recovery data before it can matter.
            [['failureCycles', '2garbage', 'missing-cursor'], [0, 0, null]],
            [['recoveryStage', [], 'missing-cursor'], [0, 0, null]],
        ];
        foreach ($this->observe(array_column($cases, 0)) as $index => [$actions, $events, $published, $live]) {
            [$cycles, $stage, $action] = $cases[$index][1];
            $this->assertSame($action === null ? [] : ['fixtur01' => $action], $actions, 'case '.$index);
            $this->assertSame(['close', 'write'], array_slice($events, -2));
            $this->assertFalse($live);
            $this->assertSame([['/fixture/state.json', ['device' => 1, 'inode' => 2,
                'offset' => strlen($this->line()), 'users' => ['fixtur01' => [
                    'failureCycles' => $cycles, 'recoveryStage' => $stage,
                ]]], 0600]], $published);
        }
    }

    /** Native cursors retain recovery, rotation, clamping and the missing/null baseline path. */
    public function testNativeAndIncompleteCursorsRetainTheirDecisionsAndPublishedBytes(): void
    {
        $cases = [
            ['offset', 0], ['offset', -1], ['offset', PHP_INT_MIN], ['offset', PHP_INT_MAX],
            ['device', 99], ['inode', 99], ['device', 0], ['inode', PHP_INT_MAX],
            ['offset', 0, 'end'], ['offset', 0, 'missing'], ['offset', null],
            ['device', null], ['inode', null], ['offset', 0, 'absent-state'],
        ];
        foreach ($this->observe($cases) as $index => [$actions, $events, $published, $live]) {
            $baseline = $index >= 9;
            $atEnd = $index === 8;
            $restart = !$baseline && !$atEnd;
            $this->assertSame($restart ? ['fixtur01' => 'restart'] : [], $actions, 'case '.$index);
            $this->assertFalse($live);
            $this->assertSame('state', $events[0]);
            $this->assertSame(['close', 'write'], array_slice($events, -2));
            $this->assertSame(['seek', $baseline || $atEnd ? strlen($this->line()) : 0], $events[1]);
            $this->assertSame([['/fixture/state.json', ['device' => 1, 'inode' => 2,
                'offset' => strlen($this->line()), 'users' => ['fixtur01' => [
                    'failureCycles' => $atEnd ? 2 : 0, 'recoveryStage' => $restart ? 1 : 0,
                ]]], 0600]], $published);
        }
    }

    /** One complete no-header failure advances an already pending recovery cycle. */
    private function line(): string
    {
        return 'fixture pmss_status="502" pmss_upstream_addr="127.0.0.1:25000"'
            .' pmss_upstream_status="502" pmss_upstream_header_time="-"'."\n";
    }

    /** Intercept scripts/lib/lighttpd/watchdogNginxLogReader.php using memory-only observations. */
    private function observe(array $cases): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('NginxCursorFixture', ['observe', 'operationObserve']).<<<'PHP'
function pmssRegularFilePathIsReadable($path) { return true; }
function pmssPathTargetIsSafe($path, $links, $missing) { return true; }
function pmssRegularFileOpenVerified($path, $entry, &$metadata) {
    $metadata = ['dev' => 1, 'ino' => 2, 'size' => strlen($GLOBALS['text'])];
    return $GLOBALS['handle'] = \pmssTestingMemoryStreamCreate($GLOBALS['text']);
}
function pmssJsonFileReadAssoc($path, $safe) { return observe('state', $GLOBALS['state']); }
function fseek($handle, $offset, $whence = SEEK_SET) {
    observe(['seek', $offset]); return \fseek($handle, $offset, $whence);
}
function fgets($handle) { observe('read'); return \fgets($handle); }
function fclose($handle) { observe('close'); return \fclose($handle); }
function pmssAtomicJsonFileWrite($path, $state, $mode) {
    observe('write'); $GLOBALS['published'][] = [$path, $state, $mode]; return true;
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/lighttpd/watchdogNginxLogReader.php', 'NginxCursorFixture');
        $script .= '$cases = '.var_export($cases, true).';$GLOBALS["text"] = '.var_export($this->line(), true).';'.<<<'PHP'
\PMSS\Testing\ProcessFixture\warningsThrow();
$rows = [];
foreach ($cases as $case) {
    [$field, $value] = $case;
    $kind = $case[2] ?? '';
    $GLOBALS['state'] = ['device' => 1, 'inode' => 2, 'offset' => 0,
        'users' => ['fixtur01' => ['failureCycles' => 2, 'recoveryStage' => 0]]];
    $target =& $GLOBALS['state'];
    if (in_array($field, ['failureCycles', 'recoveryStage'], true)) $target =& $GLOBALS['state']['users']['fixtur01'];
    $target[$field] = $value;
    $extra = null;
    if ($kind === 'object') $target[$field] = new class {
        public function __toString() { throw new \RuntimeException('cursor conversion'); }
    };
    if ($kind === 'resource') $target[$field] = $extra = \pmssTestingMemoryStreamCreate('cursor');
    if ($kind === 'end') $target[$field] = strlen($GLOBALS['text']);
    if ($kind === 'missing') unset($target[$field]);
    unset($target);
    if ($kind === 'missing-cursor') unset($GLOBALS['state']['offset']);
    if ($kind === 'absent-state') $GLOBALS['state'] = null;
    $GLOBALS['published'] = [];
    [$result, $events] = operationObserve(__NAMESPACE__.'\pmssLighttpdWatchdogNginxActionsRead',
        ['/fixture/access.log', '/fixture/state.json', [25000 => 'fixtur01']]);
    $rows[] = [$result, $events, $GLOBALS['published'], is_resource($GLOBALS['handle'])];
    if (is_resource($extra)) \fclose($extra);
}
restore_error_handler();
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }
}
