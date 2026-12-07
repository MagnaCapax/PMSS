<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once dirname(__DIR__, 2).'/testing/customerContext/files.php';

/** Stream ownership for scripts/lib/testing/customerContext/files.php. */
class CustomerContextDiscoverySafetyTest extends TestCase
{
    public function testShebangReadFaultsCloseStreamsBeforePropagating(): void
    {
        $root = $this->pmssWriteFiles($this->pmssMakeTempDir('pmss-discovery-safety-'), ['command' => 'fixture']);
        $cases = ['valid', 'read-false', 'open-false', 'open-throw', 'read-throw', 'close-throw', 'read-close-throw'];
        $expected = [];
        foreach ($cases as $case) {
            $events = [['open', 'command', 'r']];
            if (!in_array($case, ['open-false', 'open-throw'], true)) $events = array_merge($events, [['read'], ['close']]);
            $throws = strpos($case, 'throw') !== false;
            $result = $throws ? null : ($case === 'valid' ? [$root.'/command'] : []);
            array_push($expected, ...array_fill(0, $throws ? 2 : 1, [$result, true, false, $events]));
        }
        // Only the iterator reads the fixture directory; injected I/O uses memory streams.
        $script = \PMSS\Testing\ProcessFixture\source('CustomerContextDiscoveryFixture', ['caseKinds']).<<<'PHP'
use function pmssTestingMemoryStreamCreate, pmssTestingMemoryStreamClose, pmssTestingStreamOperationCapture;
class DirectoryIterator extends \DirectoryIterator {}
function fopen($path, $mode) {
    $GLOBALS['events'][] = ['open', basename($path), $mode];
    if ($GLOBALS['case'] === 'open-throw') throw $GLOBALS['faults']['read'];
    if ($GLOBALS['case'] === 'open-false') return false;
    return $GLOBALS['handles'][0] = pmssTestingMemoryStreamCreate();
}
function fgets($handle) {
    $GLOBALS['events'][] = ['read'];
    if (in_array($GLOBALS['case'], ['read-throw', 'read-close-throw'], true)) throw $GLOBALS['faults']['read'];
    return $GLOBALS['case'] === 'read-false' ? false : "#!/usr/bin/env php\n";
}
function fclose($handle) {
    return pmssTestingMemoryStreamClose($handle, $GLOBALS['events'],
        in_array($GLOBALS['case'], ['close-throw', 'read-close-throw'], true) ? $GLOBALS['faults']['close'] : null);
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/testing/customerContext/files.php', 'CustomerContextDiscoveryFixture');
        $script .= '[$root, $cases] = '.var_export([$root, $cases], true).';'.<<<'PHP'
$discovery = new class {
    use PmssCustomerContextFiles { shebangPhpFiles as public discover; }
};
$results = [];
foreach ($cases as $case) {
    foreach (caseKinds(['read' => 'read/open fault', 'close' => 'close fault'], strpos($case, 'throw') !== false) as $kind) {
        $GLOBALS['case'] = $case;
        [$result, $caught, $live] = pmssTestingStreamOperationCapture([$discovery, 'discover'], $GLOBALS['handles'], [$root]);
        $expectedFailure = in_array($case, ['close-throw', 'read-close-throw'], true)
            ? $GLOBALS['faults']['close'] : $GLOBALS['faults']['read'];
        $results[] = [$result, $caught === $expectedFailure, (bool) $live, $GLOBALS['events']];
    }
}
echo json_encode($results);
PHP;
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testDiscoveryRetainsShebangMatchingAndSortedPaths(): void
    {
        $root = $this->pmssWriteFiles($this->pmssMakeTempDir('pmss-discovery-matching-'), [
            'z-command' => "#!/usr/bin/env php\n<?php\n",
            'a-command' => "#!/usr/bin/php\n<?php\n",
            'php-extension.php' => "#!/usr/bin/php\r\n<?php\n",
            'empty' => '',
            'shell-command' => "#!/bin/bash\n",
            'php-option' => "#!/usr/bin/env php -n\n",
            'no-shebang.php' => "<?php\n",
            'nested/command' => "#!/usr/bin/php\n<?php\n",
        ]);
        $discovery = new class {
            use \PmssCustomerContextFiles { shebangPhpFiles as public discover; }
        };
        // Directories, non-PHP shebangs and PHP without shebangs remain excluded.
        $this->assertSame([$root.'/a-command', $root.'/php-extension.php', $root.'/z-command'], $discovery->discover($root));
        $this->assertSame([], $discovery->discover($root.'/missing'));
    }
}
