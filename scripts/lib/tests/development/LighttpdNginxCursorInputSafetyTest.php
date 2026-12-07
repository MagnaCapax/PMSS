<?php
/** Guard saved nginx watchdog cursor fields before identity comparison and seeking. */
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
        foreach (['device', 'inode', 'offset'] as $field) {
            foreach ([false, true, 0.0, 1.5, INF, NAN, '', '0', '1', "1\0", [], [1], ['value' => 1]] as $value) {
                $cases[] = [$field, $value];
            }
            foreach (['object', 'resource'] as $kind) $cases[] = [$field, null, $kind];
        }
        foreach ($this->observe($cases) as $index => $row) {
            $this->assertSame([[], ['state', 'close'], [], false], $row, 'case '.$index);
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
    $GLOBALS['state'][$field] = $value;
    $extra = null;
    if ($kind === 'object') $GLOBALS['state'][$field] = new class {
        public function __toString() { throw new \RuntimeException('cursor conversion'); }
    };
    if ($kind === 'resource') $GLOBALS['state'][$field] = $extra = \pmssTestingMemoryStreamCreate('cursor');
    if ($kind === 'end') $GLOBALS['state'][$field] = strlen($GLOBALS['text']);
    if ($kind === 'missing') unset($GLOBALS['state'][$field]);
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
