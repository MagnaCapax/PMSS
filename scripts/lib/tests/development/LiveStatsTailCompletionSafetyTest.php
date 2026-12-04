<?php
/** Verify live-statistics tail completion with isolated stream and closure faults. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

class LiveStatsTailCompletionSafetyTest extends TestCase
{
    public function testTailPublicationRequiresSuccessfulClosure(): void
    {
        // All path probes are intercepted; only fixture-owned memory streams open.
        $script = \PMSS\Testing\ProcessFixture\source('LiveStatsTailCompletionFixture', ['caseFailures', 'observe']);
        $script .= <<<'PHP'
function is_link($path) { return false; }
function is_file($path) { return true; }
function pmssRegularFileOpenVerified($path) {
    return $GLOBALS['handles'][] = \pmssTestingMemoryStreamCreate();
}
function fstat($handle) {
    return observe('size', $GLOBALS['case'] === 'size-false' ? false : ['size' => 2048]);
}
function fseek($handle, $offset) {
    return observe(['seek', $offset], $GLOBALS['case'] === 'seek-false' ? -1 : 0, 'seek');
}
function stream_get_contents($handle, $length) {
    $payloads = ['empty' => '', 'partial' => 'partial', 'whitespace' => "first\n last \n\n",
        'read-false' => false];
    return observe(['read', $length], $payloads[$GLOBALS['case']] ?? "first\nlatest\npartial", 'read');
}
function fclose($handle) {
    $result = $GLOBALS['closeResult'];
    return \pmssTestingMemoryStreamClose($handle, $GLOBALS['events'],
        $result instanceof \Throwable ? $result : null, $result === true, 'close');
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/liveStats.php', 'LiveStatsTailCompletionFixture');
        $script .= <<<'PHP'
$rows = [];
$cases = ['valid', 'empty', 'partial', 'whitespace', 'size-false', 'seek-false', 'read-false',
    'size-throw', 'seek-throw', 'read-throw'];
foreach ([true, false, new \RuntimeException('close'), new \Error('close')] as $closeResult) {
    foreach ($cases as $case) {
        foreach (caseFailures($case) as $operationFault) {
            $GLOBALS['closeResult'] = $closeResult;
            [$result, $caught, $live] = \pmssTestingStreamOperationCapture(
                __NAMESPACE__.'\\pmssLiveStatsLastLine', $GLOBALS['handles'], ['/fixture/log']);
            // Compare object identity, including when a close fault supersedes a read fault.
            $expectedFault = $closeResult instanceof \Throwable ? $closeResult : $operationFault;
            $rows[] = [$result, $caught === $expectedFault, $GLOBALS['events'], $live];
        }
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach (['true', 'false', 'exception', 'error'] as $close) {
            foreach (['valid', 'empty', 'partial', 'whitespace', 'size-false', 'seek-false', 'read-false',
                'size-throw', 'seek-throw', 'read-throw'] as $case) {
                $events = ['size'];
                if (strpos($case, 'size-') !== 0) $events[] = ['seek', 1024];
                if (strpos($case, 'size-') !== 0 && strpos($case, 'seek-') !== 0) $events[] = ['read', 1024];
                $events[] = 'close';
                $line = $close === 'true' && $case === 'valid' ? 'latest'
                    : ($close === 'true' && $case === 'whitespace' ? ' last ' : null);
                // Throwing phases run once for each throwable family, with identical observations.
                array_push($expected, ...array_fill(0, substr($case, -6) === '-throw' ? 2 : 1,
                    [$line, true, $events, 0]));
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }
}
