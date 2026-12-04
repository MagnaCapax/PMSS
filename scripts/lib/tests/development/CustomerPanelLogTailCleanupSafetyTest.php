<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/appsRuntime.php';

/** Stream cleanup in etc/skel/www/appsRuntime.php and userMediaStackPanel.php. */
class CustomerPanelLogTailCleanupSafetyTest extends TestCase
{
    public function testTailIoFaultsCloseStreamsAndPreserveResults(): void
    {
        $cases = ['valid', 'small', 'empty', 'missing', 'symlink', 'size-false', 'open-false', 'seek-false',
            'read-false', 'open-throw', 'seek-throw', 'read-throw', 'close-throw', 'read-close-throw'];
        // Export just the two readers; no customer files or processes are touched.
        $script = \PMSS\Testing\ProcessFixture\source('CustomerPanelLogTailFixture', ['caseKinds']).<<<'PHP'
use function pmssTestingMemoryStreamCreate, pmssTestingMemoryStreamClose, pmssTestingStreamOperationCapture;
function pmssCustomerHomePath($home, $relative) { return $home.'/'.$relative; }
function pmssCustomerAppsMediaIdsRead() { return ['jellyfin']; }
function is_file($path) { return $GLOBALS['case'] !== 'missing'; }
function is_link($path) { return $GLOBALS['case'] === 'symlink'; }
function filesize($path) {
    return $GLOBALS['case'] === 'size-false' ? false : ($GLOBALS['case'] === 'small' ? 10 : 20000);
}
function fopen($path, $mode) {
    $GLOBALS['events'][] = ['open', $path, $mode];
    if ($GLOBALS['case'] === 'open-throw') throw $GLOBALS['faults']['read'];
    if ($GLOBALS['case'] === 'open-false') return false;
    return $GLOBALS['handles'][0] = pmssTestingMemoryStreamCreate();
}
function fseek($handle, $offset, $whence) {
    $GLOBALS['events'][] = ['seek', $offset, $whence];
    if ($GLOBALS['case'] === 'seek-throw') throw $GLOBALS['faults']['read'];
    return $GLOBALS['case'] === 'seek-false' ? -1 : 0;
}
function stream_get_contents($handle, $length = -1) {
    $GLOBALS['events'][] = ['read', $length];
    if (in_array($GLOBALS['case'], ['read-throw', 'read-close-throw'], true)) throw $GLOBALS['faults']['read'];
    if ($GLOBALS['case'] === 'read-false') return false;
    return $GLOBALS['case'] === 'empty' ? '' : " \t<tail>&\nsecond\n";
}
function fclose($handle) {
    return pmssTestingMemoryStreamClose($handle, $GLOBALS['events'],
        in_array($GLOBALS['case'], ['close-throw', 'read-close-throw'], true) ? $GLOBALS['faults']['close'] : null);
}
PHP;
        $script .= \pmssTestingFunctionExports(['pmssMediaStackPanelLogTailRead', 'pmssAppsLogTailRead'], 'CustomerPanelLogTailFixture');
        $script .= '$cases = '.var_export($cases, true).';'.<<<'PHP'
$results = [];
foreach (['panel', 'apps'] as $reader) {
    foreach ($cases as $case) {
        foreach (caseKinds(['read' => 'I/O fault', 'close' => 'close fault'], strpos($case, 'throw') !== false) as $kind) {
            $GLOBALS['case'] = $case;
            [$result, $caught, $live] = pmssTestingStreamOperationCapture(__NAMESPACE__.'\\'.($reader === 'panel'
                ? 'pmssMediaStackPanelLogTailRead' : 'pmssAppsLogTailRead'), $GLOBALS['handles'], $reader === 'panel' ? ['/fixture'] : ['/fixture', 'jellyfin']);
            $expectedFailure = in_array($case, ['close-throw', 'read-close-throw'], true)
                ? $GLOBALS['faults']['close'] : $GLOBALS['faults']['read'];
            $results[] = [$reader, $case, $result, $caught === $expectedFailure, (bool) $live, $GLOBALS['events']];
        }
    }
}
echo json_encode($results);
PHP;
        $expected = [];
        foreach (['panel', 'apps'] as $reader) foreach ($cases as $case) {
            $refused = $case === 'missing' || ($reader === 'panel' && $case === 'size-false')
                || ($reader === 'apps' && $case === 'symlink');
            $events = [];
            if (!$refused) {
                $events[] = ['open', '/fixture/'.($reader === 'panel' ? '.install-media-stack.log'
                    : '.config/jellyfin/log/jellyfin.log'), 'rb'];
                if (!in_array($case, ['open-false', 'open-throw'], true)) {
                    if (!in_array($case, ['small', 'size-false'], true)) {
                        $events[] = ['seek', $reader === 'panel' ? -6000 : -16384, SEEK_END];
                    }
                    if ($case !== 'seek-throw') $events[] = ['read', $reader === 'panel' ? -1 : 16384];
                    $events[] = ['close'];
                }
            }
            $expectedResult = strpos($case, 'throw') !== false ? null
                : ($refused || in_array($case, ['open-false', 'read-false', 'empty'], true) ? ''
                    : ($reader === 'panel' ? "<tail>&\nsecond\n" : "&lt;tail&gt;&amp;\nsecond"));
            $expected[] = $row = [$reader, $case, $expectedResult, true, false, $events];
            if (strpos($case, 'throw') !== false) $expected[] = $row;
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }
}
