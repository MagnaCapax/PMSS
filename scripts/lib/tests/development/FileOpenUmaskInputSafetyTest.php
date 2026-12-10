<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once __DIR__.'/../../runtime/filesystemStream.php';
require_once dirname(__DIR__, 4).'/etc/skel/bin/pmssSupport/localFilesystem.php';

/** Check runtime/filesystemStream.php and pmssSupport/localFilesystem.php with memory-only opens. */
class FileOpenUmaskInputSafetyTest extends TestCase
{
    public function testMalformedOpensDoNotChangeUmaskOrReachTheOpener(): void
    {
        $cases = [];
        foreach (['', "\0fixture", "fixture\0state", "fixture\0"] as $path) {
            $cases[] = [$path, 'wb', 'success'];
        }
        foreach (['', "\0wb", "w\0b", "wb\0"] as $mode) {
            $cases[] = ['/fixture/state', $mode, 'success'];
        }
        foreach (['pmss', 'pmssSupportLocal'] as $prefix) {
            $this->assertSame(array_fill(0, count($cases), [false, false, true, 0022, []]), $this->observeOpens($cases, $prefix));
        }
    }

    public function testValidOpensRetainArgumentsResultsOwnershipAndMaskRestoration(): void
    {
        $cases = $expected = [];
        // Relative paths, spaces and the existing mode modifiers remain caller policy.
        foreach (['/fixture/state', 'relative state', 'php://memory'] as $path) {
            foreach (['r', 'rbn', 'x', 'ce', 'ab'] as $mode) {
                foreach (['success', 'false', 'RuntimeException', 'Error'] as $outcome) {
                    $cases[] = [$path, $mode, $outcome];
                    $expected[] = [$outcome === 'false' ? false : null, $outcome === 'success', true, 0022,
                        [['umask', 0077], ['open', $path, $mode, 0077], ['umask', 0022]]];
                }
            }
        }
        foreach (['pmss', 'pmssSupportLocal'] as $prefix) {
            $this->assertSame($expected, $this->observeOpens($cases, $prefix), $prefix.' acquisition');
        }
    }

    public function testMalformedOpenResultsRestoreMaskWithoutTransferringUnrelatedResources(): void
    {
        foreach (['pmss', 'pmssSupportLocal'] as $prefix) {
            $script = $this->openFixture($prefix)
                .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
$values = \pmssTestingInvalidStreamValues($context, [null, false, true, 0, 1, 0.0, 1.0, '', 'stream']);
$values[] = $text = \pmssTestingStringableValue('stream', new \Error('unexpected conversion'));
$failures = [];
foreach ($values as $index => $value) {
    $GLOBALS['mask'] = 0022;
    $GLOBALS['openResult'] = $value;
    [$result, $events] = operationObserve($opener, ['/fixture/state', 'wb', 0077]);
    if ($result !== false || $GLOBALS['mask'] !== 0022
        || $events !== [['umask', 0077], ['open', '/fixture/state', 'wb', 0077], ['umask', 0022]]) {
        $failures[] = $index;
    }
}
echo json_encode([$failures, is_resource($context), get_resource_type($context), $text->calls]);
PHP;
            $this->assertSame([[], true, 'stream-context', 0], $this->pmssRunInlinePhpJson($script), $prefix.' refusal');
        }
    }

    /** Isolate opener faults and process-mask observations with memory streams only. */
    private function openFixture(string $prefix): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('FileOpenUmaskFixture', ['observe', 'operationObserve']).<<<'PHP'
use function pmssTestingMemoryStreamCreate, pmssTestingStreamLeaksClose;
function umask($mask) {
    $previous = observe(['umask', $mask], $GLOBALS['mask'], 'umask');
    $GLOBALS['mask'] = $mask;
    return $previous;
}
function fopen($path, $mode) {
    observe(['open', $path, $mode, $GLOBALS['mask']], null, 'open');
    if (array_key_exists('openResult', $GLOBALS)) return $GLOBALS['openResult'];
    if ($GLOBALS['outcome'] === 'false') return false;
    return $GLOBALS['stream'] = pmssTestingMemoryStreamCreate();
}
PHP;
        return $script.\pmssTestingFunctionExport($prefix.'FileOpenWithUmask', 'FileOpenUmaskFixture')
            .'$opener = '.var_export('FileOpenUmaskFixture\\'.$prefix.'FileOpenWithUmask', true).';';
    }

    private function observeOpens(array $cases, string $prefix): array
    {
        $script = $this->openFixture($prefix).'$cases = '.var_export($cases, true).';'.<<<'PHP'
$results = [];
foreach ($cases as [$path, $mode, $outcome]) {
    $GLOBALS['mask'] = 0022;
    $GLOBALS['stream'] = null;
    $GLOBALS['faults'] = ['open' => $outcome === 'RuntimeException' || $outcome === 'Error' ? new $outcome('open failure') : null];
    [[$result, $caught], $events] = operationObserve('pmssTestingOperationCapture',
        [$opener, [$path, $mode, 0077]]);
    $live = is_resource($GLOBALS['stream']);
    $results[] = [is_resource($result) ? null : $result,
        $live && $result === $GLOBALS['stream'], $caught === $GLOBALS['faults']['open'], $GLOBALS['mask'], $events];
    pmssTestingStreamLeaksClose([$GLOBALS['stream']]);
}
echo json_encode($results);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }
}
