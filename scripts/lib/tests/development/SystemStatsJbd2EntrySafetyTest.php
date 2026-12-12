<?php
/** Verify journal directory-entry types and acquisition refusal without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/systemStats/jbd2.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

final class SystemStatsJbd2EntrySafetyTest extends TestCase
{
    public function testMalformedEntriesCannotConvertConsumeOrCertifyASibling(): void
    {
        $this->assertSame([0, true, false, 0, 0, 0], \pmssTestingTextContainerCapture('md1-8', function ($containers, $stream) {
            $values = array_merge([null, false, true, 0, 1, -1, 0.0, 1.5, INF, NAN], $containers);
            $this->pmssAssertNoPhpWarnings(function () use ($values): void {
                foreach ($values as $entry) {
                    // A valid match cannot hide malformed evidence anywhere in discovery.
                    foreach ([[$entry], [$entry, 'md1-8'], ['md1-8', $entry], ['md1-8', $entry, 'md1-9']] as $entries) {
                        $this->assertSame(null, \pmssSystemStatsJbd2DirectoryFor('md1', $entries));
                    }
                }
            });
            return ftell($stream);
        }));
    }

    public function testNativeStringsRetainWholeMatchingAndAmbiguityRules(): void
    {
        foreach ([
            [[], null], [['.', '..', 'md1-8'], 'md1-8'],
            [[9 => 'md1-8', 2 => 'md11-8', 'other' => 'md1p1-8'], 'md1-8'],
            [['md1-8', 'md1-9'], null], [['md1-8', 'md1-8'], null],
            [['', '0', 'md1', 'md1-8/extra', "md1-8\n", "md1-8\0"], null],
            [['unrelated', "md1-8\0", 'md1-08'], 'md1-08'],
        ] as [$entries, $expected]) {
            $this->assertSame($expected, \pmssSystemStatsJbd2DirectoryFor('md1', $entries));
        }
    }

    public function testMalformedDiscoverySkipsInfoReadWithoutConversionOrConsumption(): void
    {
        $this->assertSame([[[], 0], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('md1-8', static function ($containers, $stream) {
    $failures = [];
    foreach (array_merge([null, false, true, 0, 1, -1, 0.0, 1.5, INF, NAN], $containers) as $index => $entry) {
        foreach ([[$entry], [$entry, 'md1-8'], ['md1-8', $entry]] as $position => $entries) {
            if (readObserve($entries) !== ['na', discoveryEvents()]) $failures[] = [$index, $position];
        }
    }
    return [$failures, ftell($stream)];
}));
PHP));
    }

    public function testNativeDiscoveryRetainsInfoReadOrderAndMissingFallback(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$failures = [];
foreach ([[], ['.', '..'], ['md2-8'], ['md1-8', 'md1-9'], ['md1-8', 'md1-8'],
    ['md1-8'], [9 => 'md1-8', 2 => 'md11-8']] as $index => $entries) {
    $events = discoveryEvents();
    $expected = 'na';
    if ($index >= 5) {
        $events[] = ['read', '/fixture/journal/md1-8/info'];
        $expected = '0/0/na/na/na/na/na/na/na';
    }
    if (readObserve($entries) !== [$expected, $events]) $failures[] = $index;
}
echo json_encode($failures);
PHP));
    }

    /** Load scripts/lib/systemStats/observe.php beside synthetic discovery reads and the real selector. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('SystemStatsJbd2EntryFixture', ['observe', 'operationObserve', 'warningsThrow'])
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function discoveryEvents() {
    return [['read', '/fixture/mounts'], ['link', '/fixture/sys/9:1'], ['scan', '/fixture/journal']];
}
function pmssReadRegularFileContents($path) {
    return observe(['read', $path], $path === '/fixture/mounts'
        ? "48 29 9:1 / /home rw - ext4 /dev/md1 rw\n" : "0 transactions (0 requested), each up to 1 blocks\n");
}
function readlink($path) { return observe(['link', $path], '../../devices/md1'); }
function scandir($path) { return observe(['scan', $path], $GLOBALS['entries']); }
function readObserve($entries) {
    $GLOBALS['entries'] = $entries;
    return operationObserve(__NAMESPACE__.'\\pmssSystemStatsJbd2HomeRead', ['/fixture/mounts', '/fixture/sys', '/fixture/journal']);
}
warningsThrow();
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/systemStats/observe.php', 'SystemStatsJbd2EntryFixture');
    }
}
