<?php
/** Verify journal matcher failure handling and unchanged selection without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

final class SystemStatsJbd2MatchSafetyTest extends TestCase
{
    public function testMatcherFailureRetainsUnavailableSelectorWithoutWarnings(): void
    {
        $this->assertSame(array_fill(0, 5, [null, ['match']]), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$GLOBALS['matching'] = false;
$rows = [];
foreach ([[], ['.', '..'], ['md1-8'], ['md1-8', 'md1-9'], [9 => 'md1-8']] as $entries) {
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssSystemStatsJbd2DirectoryFor', ['md1', $entries]);
}
echo json_encode($rows);
PHP));
    }

    public function testNativeMatchingRetainsKeysEscapingAndAmbiguityRules(): void
    {
        $this->assertSame([null, 'md1-8', null, null, 'dm-0-8', 'cciss!c0d0-8', 'sda.1-08', 'dev+-8'],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$GLOBALS['matching'] = true;
$rows = [];
foreach ([
    ['md1', ['.', '..', 'md11-8']], ['md1', [9 => 'md1-8', 'other' => 'md11-8']],
    ['md1', ['md1-8', 'md1-9']], ['md1', ['md1-8', 'md1-8']],
    ['dm-0', ['dm-0-8']], ['cciss!c0d0', ['cciss!c0d0-8']],
    ['sda.1', ['sdax1-8', 'sda.1-08']], ['dev+', ['dev-8', 'dev+-8']],
] as [$device, $entries]) $rows[] = pmssSystemStatsJbd2DirectoryFor($device, $entries);
echo json_encode($rows);
PHP));
    }

    public function testInvalidInputsRetainRefusalBeforeMatcher(): void
    {
        $this->assertSame(array_fill(0, 6, [null, []]), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$GLOBALS['matching'] = true;
$rows = [];
foreach ([['', []], ['.', []], ['..', []], ['bad/name', []], ['md1', [null]], ['md1', ['md1-8', []]]]
    as [$device, $entries]) {
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssSystemStatsJbd2DirectoryFor', [$device, $entries]);
}
echo json_encode($rows);
PHP));
    }

    public function testMatcherFailureSkipsJournalInfoRead(): void
    {
        $this->assertSame(['na', ['mount', 'link', 'scan', 'match']],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$GLOBALS['matching'] = false;
$GLOBALS['entries'] = ['md1-8'];
echo json_encode(operationObserve(__NAMESPACE__.'\\pmssSystemStatsJbd2HomeRead'));
PHP));
    }

    public function testNativeMatchingRetainsInfoReadOrderAndUnavailableResults(): void
    {
        $events = ['mount', 'link', 'scan', 'match'];
        $this->assertSame([['na', $events], ['na', $events],
            ['0/0/na/na/na/na/na/na/na', array_merge($events, ['info'])]],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$GLOBALS['matching'] = true;
$rows = [];
foreach ([[], ['md1-8', 'md1-9'], [9 => 'md1-8']] as $entries) {
    $GLOBALS['entries'] = $entries;
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssSystemStatsJbd2HomeRead');
}
echo json_encode($rows);
PHP));
    }

    public function testMatcherThrowablesRetainIdentity(): void
    {
        $this->assertSame(array_fill(0, 2, [null, true, ['match']]),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$GLOBALS['matching'] = true;
$rows = [];
foreach (caseKinds(['match' => 'matching fault']) as $type) {
    [[$result, $caught], $events] = operationObserve('pmssTestingOperationCapture',
        [__NAMESPACE__.'\\pmssSystemStatsJbd2DirectoryFor', ['md1', ['md1-8']]]);
    $rows[] = [$result, $caught === $GLOBALS['faults']['match'], $events];
}
echo json_encode($rows);
PHP));
    }

    /** Intercept scripts/lib/systemStats/jbd2.php matching and all observer filesystem reads. */
    private function fixture(): string
    {
        return \PMSS\Testing\ProcessFixture\source('SystemStatsJbd2MatchFixture',
            ['observe', 'operationObserve', 'caseKinds', 'warningsThrow']).<<<'PHP'
function preg_grep($pattern, $entries) {
    observe('match');
    return $GLOBALS['matching'] ? \preg_grep($pattern, $entries) : false;
}
function pmssReadRegularFileContents($path) {
    return $path === '/proc/self/mountinfo'
        ? observe('mount', "48 29 9:1 / /home rw - ext4 /dev/md1 rw\n")
        : observe('info', "0 transactions (0 requested), each up to 1 blocks\n");
}
function readlink($path) { return observe('link', '../../devices/md1'); }
function scandir($path) { return observe('scan', $GLOBALS['entries']); }
warningsThrow();
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/systemStats/jbd2.php', 'SystemStatsJbd2MatchFixture')
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/systemStats/observe.php', 'SystemStatsJbd2MatchFixture');
    }
}
