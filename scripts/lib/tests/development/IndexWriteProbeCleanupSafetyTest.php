<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/** Isolated write-probe cleanup in etc/skel/www/index.php; run on testing machines. */
class IndexWriteProbeCleanupSafetyTest extends TestCase
{
    public function testProbeCleanupAttemptsRemovalAfterCloseFaults(): void
    {
        // Extract only this helper, avoiding panel rendering and remote frame loading.
        $source = $this->pmssReadRepoFile('etc/skel/www/index.php');
        $start = strpos($source, 'function pmssGuiFramesDirectoryWritable(');
        $end = strpos($source, '/** Apply the customer frame-source preference');
        $this->assertTrue($start !== false && $end !== false && $end > $start);
        $script = 'namespace IndexWriteProbeFixture; require '.var_export(dirname(__DIR__, 2).'/testing/processFixture.php', true).';'.<<<'PHP'
use function pmssTestingMemoryStreamCreate, pmssTestingStreamOperationCapture;
use function PMSS\Testing\ProcessFixture\caseKinds;
function uniqid($prefix, $entropy) { return 'fixture'; }
function fopen($path, $mode) {
    $GLOBALS['events'][] = ['open', $path, $mode];
    if (in_array('open', $GLOBALS['phases'], true)) throw $GLOBALS['faults']['io'];
    if ($GLOBALS['case'] === 'open-false') return false;
    return $GLOBALS['handles'][] = pmssTestingMemoryStreamCreate();
}
function fwrite($handle, $payload) {
    $GLOBALS['events'][] = ['write', $payload];
    if (in_array('write', $GLOBALS['phases'], true)) throw $GLOBALS['faults']['io'];
    if ($GLOBALS['case'] === 'write-false') return false;
    return $GLOBALS['case'] === 'write-zero' ? 0 : 1;
}
function fflush($handle) {
    $GLOBALS['events'][] = ['flush'];
    if (in_array('flush', $GLOBALS['phases'], true)) throw $GLOBALS['faults']['io'];
    return $GLOBALS['case'] !== 'flush-false';
}
function fclose($handle) {
    return \pmssTestingMemoryStreamClose($handle, $GLOBALS['events'],
        in_array('close', $GLOBALS['phases'], true) ? $GLOBALS['faults']['close'] : null, $GLOBALS['case'] !== 'close-false');
}
function unlink($path) {
    $GLOBALS['events'][] = ['unlink', $path];
    if (in_array('unlink', $GLOBALS['phases'], true)) throw $GLOBALS['faults']['unlink'];
    return $GLOBALS['case'] !== 'unlink-false';
}
PHP;
        $script .= substr($source, $start, $end - $start);
        $script .= <<<'PHP'
$results = [];
$cases = ['valid', 'open-false', 'write-false', 'write-zero', 'flush-false', 'close-false',
    'unlink-false', 'open', 'write', 'flush', 'close', 'unlink', 'write-close',
    'flush-close', 'write-unlink', 'close-unlink', 'write-close-unlink'];
foreach ($cases as $case) {
    foreach (caseKinds(['io' => 'I/O fault', 'close' => 'close fault', 'unlink' => 'unlink fault']) as $kind) {
        $GLOBALS['case'] = $case; $GLOBALS['phases'] = explode('-', $case);
        // Ordinary false-result cases do not inject exceptions.
        if (strpos($case, '-false') !== false || $case === 'write-zero') $GLOBALS['phases'] = [];
        [$result, $caught, $live] = pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssGuiFramesDirectoryWritable', $GLOBALS['handles'], ['/fixture/']);
        $expectedFailure = null;
        foreach (['open' => 'io', 'write' => 'io', 'flush' => 'io', 'close' => 'close', 'unlink' => 'unlink'] as $step => $failure) {
            if (in_array($step, $GLOBALS['phases'], true)) $expectedFailure = $GLOBALS['faults'][$failure];
        }
        $results[] = [$case, $result, $caught === $expectedFailure, (bool) $live, $GLOBALS['events']];
    }
}
echo json_encode($results);
PHP;
        $results = $this->pmssRunInlinePhpJson($script);
        $this->assertSame(34, count($results));
        foreach ($results as [$case, $result, $sameFailure, $live, $events]) {
            $path = '/fixture/.pmss-gui-write-fixture';
            $expected = [['open', $path, 'x']];
            if (!in_array($case, ['open', 'open-false'], true)) {
                $expected[] = ['write', '1'];
                if (strpos($case, 'write') !== 0) $expected[] = ['flush'];
                $expected[] = ['close'];
                $expected[] = ['unlink', $path];
            }
            $ordinary = in_array($case, ['valid', 'open-false', 'write-false', 'write-zero',
                'flush-false', 'close-false', 'unlink-false'], true);
            $expectedResult = $ordinary
                ? in_array($case, ['valid', 'close-false', 'unlink-false'], true) : null;
            $this->assertSame([$expectedResult, true, false, $expected],
                [$result, $sameFailure, $live, $events], $case);
        }
    }
}
