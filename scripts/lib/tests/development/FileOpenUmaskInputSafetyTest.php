<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CaseRowsTestCase.php';
require_once __DIR__.'/../../testing/streamFixture.php';

/** Check runtime/filesystemStream.php and pmssSupport/localFilesystem.php with memory-only opens. */
class FileOpenUmaskInputSafetyTest extends CaseRowsTestCase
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
            // Invalid raw arguments cannot reach a boundary even when every later stage would throw.
            foreach ([null, 'RuntimeException', 'Error'] as $pending) {
                $this->assertSame(array_fill(0, count($cases), [false, false, true, 0022, []]), $this->observeOpens($cases, $prefix, $pending));
            }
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
            $this->assertSame([[], true, 'stream-context', 0], $this->pmssRunInlinePhpJson($this->openFixture($prefix)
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
PHP), $prefix.' refusal');
        }
    }

    public function testMaskBoundaryFaultsRetainShortCircuitAndFinallyPrecedence(): void
    {
        $cases = $expected = [];
        foreach ([null, 'RuntimeException', 'Error'] as $apply) {
            foreach (['success', 'false', 'RuntimeException', 'Error'] as $outcome) {
                foreach ([null, 'RuntimeException', 'Error'] as $restore) {
                    $cases[] = [$apply, $outcome, $restore];
                    $opened = $apply === null && $outcome === 'success';
                    $faulted = $apply !== null || $restore !== null || in_array($outcome, ['RuntimeException', 'Error'], true);
                    $expected[] = [$faulted ? null : $opened, true, $opened,
                        $apply === null && $restore !== null ? 0077 : 0022, $apply !== null ? [['umask', 0077]]
                            : [['umask', 0077], ['open', '/fixture/state', 'wb', 0077], ['umask', 0022]]];
                }
            }
        }
        foreach (['pmss', 'pmssSupportLocal'] as $prefix) {
            $this->assertSame($expected, $this->pmssRunCaseRowsFixture($this->openFixture($prefix), $cases, <<<'PHP'
    [$apply, $outcome, $restore] = $case;
    $GLOBALS['mask'] = 0022;
    $GLOBALS['stream'] = null;
    $GLOBALS['faults'] = ['apply' => $apply === null ? null : new $apply('mask acquisition fault'),
        'open' => in_array($outcome, ['RuntimeException', 'Error'], true) ? new $outcome('open fault') : null,
        'restore' => $restore === null ? null : new $restore('mask restoration fault')];
    [$result, $caught, $events] = operationCaptureObserve($opener, ['/fixture/state', 'wb', 0077]);
    // Acquisition faults skip the try; restoration faults take normal finally precedence.
    $failure = $GLOBALS['faults']['apply'] ?? $GLOBALS['faults']['restore'] ?? $GLOBALS['faults']['open'];
    $rows[] = [is_resource($result) ? $result === $GLOBALS['stream'] : $result,
        $caught === $failure, is_resource($GLOBALS['stream']), $GLOBALS['mask'], $events];
    // Observe before closing fixture streams; no native process mask is changed by the shim.
    pmssTestingStreamLeaksClose([$GLOBALS['stream']]);
PHP), $prefix.' mask boundaries');
        }
    }

    /** Isolate opener faults and process-mask observations with memory streams only. */
    private function openFixture(string $prefix): string
    {
        return $this->pmssObservationLibraryFixture('FileOpenUmaskFixture', $prefix === 'pmss'
            ? 'scripts/lib/runtime/filesystemStream.php' : 'etc/skel/bin/pmssSupport/localFilesystem.php', <<<'PHP'
use function pmssTestingStreamLeaksClose;
function umask($mask) {
    $previous = observe(['umask', $mask], $GLOBALS['mask'], $GLOBALS['events'] === [] ? 'apply' : 'restore');
    $GLOBALS['mask'] = $mask;
    return $previous;
}
PHP
            .\pmssTestingMemoryStreamOpenSource('observe(["open", $path, $mode, $GLOBALS["mask"]], null, "open"); '
                .'if (array_key_exists("openResult", $GLOBALS)) return $GLOBALS["openResult"]; '
                .'if ($GLOBALS["outcome"] === "false") return false;', '$GLOBALS["stream"]'),
            ['observe', 'operationObserve', 'operationCaptureObserve'])
            .'$opener = '.var_export('FileOpenUmaskFixture\\'.$prefix.'FileOpenWithUmask', true).';';
    }

    private function observeOpens(array $cases, string $prefix, ?string $pending = null): array
    {
        return $this->pmssRunCaseRowsFixture($this->openFixture($prefix).'$pending = '.var_export($pending, true).';', $cases, <<<'PHP'
    [$path, $mode, $outcome] = $case;
    $GLOBALS['mask'] = 0022;
    $GLOBALS['stream'] = null;
    $failure = $outcome === 'RuntimeException' || $outcome === 'Error' ? new $outcome('open failure') : null;
    $pendingFault = $pending === null ? null : new $pending('pending boundary fault');
    $GLOBALS['faults'] = ['apply' => $pendingFault, 'open' => $failure ?? $pendingFault, 'restore' => $pendingFault];
    [$result, $caught, $events] = operationCaptureObserve($opener, [$path, $mode, 0077]);
    $rows[] = [is_resource($result) ? null : $result,
        is_resource($GLOBALS['stream']) && $result === $GLOBALS['stream'], $caught === $failure, $GLOBALS['mask'], $events];
    pmssTestingStreamLeaksClose([$GLOBALS['stream']]);
PHP);
    }
}
