<?php
/** Verify journal matcher failure handling and unchanged selection without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CaseRowsTestCase.php';
require_once __DIR__.'/../../testing/TextContainerEvidenceTestTrait.php';

final class SystemStatsJbd2MatchSafetyTest extends CaseRowsTestCase
{
    use TextContainerEvidenceTestTrait;
    public function testMatcherFailureRetainsUnavailableSelectorWithoutWarnings(): void
    {
        $this->assertSame(array_fill(0, 5, [null, ['match']]), $this->pmssRunCaseRowsFixture(
            $this->fixture().'$GLOBALS[\'matching\'] = false;'."\n", [[], ['.', '..'], ['md1-8'], ['md1-8', 'md1-9'], [9 => 'md1-8']], <<<'PHP'
$rows[] = operationObserve(__NAMESPACE__.'\\pmssSystemStatsJbd2DirectoryFor', ['md1', $case]);
PHP));
    }

    public function testNativeMatchingRetainsKeysEscapingAndAmbiguityRules(): void
    {
        $this->assertSame([null, 'md1-8', null, null, 'dm-0-8', 'cciss!c0d0-8', 'sda.1-08', 'dev+-8'],
            $this->pmssRunCaseRowsFixture($this->fixture().'$GLOBALS[\'matching\'] = true;'."\n", [
    ['md1', ['.', '..', 'md11-8']], ['md1', [9 => 'md1-8', 'other' => 'md11-8']],
    ['md1', ['md1-8', 'md1-9']], ['md1', ['md1-8', 'md1-8']],
    ['dm-0', ['dm-0-8']], ['cciss!c0d0', ['cciss!c0d0-8']],
    ['sda.1', ['sdax1-8', 'sda.1-08']], ['dev+', ['dev-8', 'dev+-8']],
], <<<'PHP'
[$device, $entries] = $case;
$rows[] = pmssSystemStatsJbd2DirectoryFor($device, $entries);
PHP));
    }

    public function testInvalidInputsRetainRefusalBeforeMatcher(): void
    {
        $this->assertSame(array_fill(0, 6, [null, []]), $this->pmssRunCaseRowsFixture(
            $this->fixture().'$GLOBALS[\'matching\'] = true;'."\n", [
    ['', []], ['.', []], ['..', []], ['bad/name', []], ['md1', [null]], ['md1', ['md1-8', []]],
], <<<'PHP'
[$device, $entries] = $case;
$rows[] = operationObserve(__NAMESPACE__.'\\pmssSystemStatsJbd2DirectoryFor', [$device, $entries]);
PHP));
    }

    public function testMatcherFailureSkipsJournalInfoRead(): void
    {
        $this->assertSame(['na', ['mount', 'link', 'scan', 'match']],
            $this->pmssRunObservationRowsFixture($this->fixture(), '',
                "operationObserve(__NAMESPACE__.'\\\\pmssSystemStatsJbd2HomeRead')",
                '$GLOBALS[\'matching\'] = false; $GLOBALS[\'entries\'] = [\'md1-8\'];'));
    }

    public function testNativeMatchingRetainsInfoReadOrderAndUnavailableResults(): void
    {
        $events = ['mount', 'link', 'scan', 'match'];
        $this->assertSame([['na', $events], ['na', $events],
            ['0/0/na/na/na/na/na/na/na', array_merge($events, ['info'])]],
            $this->pmssRunCaseRowsFixture($this->fixture().'$GLOBALS[\'matching\'] = true;'."\n", [[], ['md1-8', 'md1-9'], [9 => 'md1-8']], <<<'PHP'
$GLOBALS['entries'] = $case;
$rows[] = operationObserve(__NAMESPACE__.'\\pmssSystemStatsJbd2HomeRead');
PHP));
    }

    public function testMatcherThrowablesRetainIdentity(): void
    {
        $this->assertSame(array_fill(0, 2, [null, true, ['match']]),
            $this->pmssRunObservationRowsFixture($this->fixture(), '',
                "operationFaultRows(['match' => 'matching fault'], __NAMESPACE__.'\\\\pmssSystemStatsJbd2DirectoryFor', ['md1', ['md1-8']])",
                '$GLOBALS[\'matching\'] = true;'));
    }

    /** Intercept scripts/lib/systemStats/jbd2.php matching and all observer filesystem reads. */
    private function fixture(): string
    {
        return $this->pmssObservationFixture('SystemStatsJbd2MatchFixture', 'scripts/lib/systemStats/jbd2.php', <<<'PHP'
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
PHP
            , ['observe', 'operationObserve', 'operationFaultRows', 'warningsThrow'], ['observe.php']);
    }
}
