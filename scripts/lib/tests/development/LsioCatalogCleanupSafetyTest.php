<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

/** Catalog publication faults use simulated files, without changing a real snapshot. */
class LsioCatalogCleanupSafetyTest extends TestCase
{
    public function testUnpublishedFilesAreRemovedBeforeReturningOrPropagating(): void
    {
        $script = \PMSS\Testing\ProcessFixture\source('LsioCatalogCleanupFixture', ['caseKinds']).<<<'PHP'
function observe($stage, array $arguments) {
    return \PMSS\Testing\ProcessFixture\observe(array_merge([$stage], $arguments), $stage === 'unlink'
        ? $GLOBALS['cleanup'] !== 'false' : ($stage !== $GLOBALS['stage'] || $GLOBALS['outcome'] !== 'false'), $stage);
}
// Intercept every publication operation; only the source loader reads real files.
function tempnam($directory, $prefix) {
    if (!observe('tempnam', [$directory, $prefix])) return false;
    $GLOBALS['temporaryExists'] = true;
    return '/fixture/.pmss-lsio-tmp';
}
function pmssFileWriteComplete($path, $output) {
    return observe('write', [$path, $output]);
}
function chmod($path, $mode) { return observe('chmod', [$path, $mode]); }
function rename($source, $target) {
    if (!observe('rename', [$source, $target])) return false;
    $GLOBALS['temporaryExists'] = false;
    $GLOBALS['snapshot'] = $GLOBALS['body'];
    return true;
}
function unlink($path) {
    if (!observe('unlink', [$path])) return false;
    $GLOBALS['temporaryExists'] = false;
    return true;
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/dev/appsLsioCatalogBuild.php', 'LsioCatalogCleanupFixture');
        $script .= <<<'PHP'
$results = [];
foreach (json_decode(getenv('PMSS_TEST_LSIO_CLEANUP'), true) as [$stage, $outcome, $cleanup, $body])
foreach (caseKinds([$stage => 'publication failure'], $outcome === 'throw') as $kind) {
    $GLOBALS['stage'] = $stage; $GLOBALS['outcome'] = $outcome;
    $GLOBALS['cleanup'] = $cleanup; $GLOBALS['body'] = $body;
    $GLOBALS['cleanupFailure'] = in_array($cleanup, ['', 'false'], true) ? null : new $cleanup('cleanup failure');
    $GLOBALS['faults']['unlink'] = $GLOBALS['cleanupFailure'];
    $GLOBALS['temporaryExists'] = false; $GLOBALS['snapshot'] = 'previous';
    [$result, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\pmssLsioCatalogWrite', ['/fixture/catalog.php', $body]);
    $results[] = [$result, $caught === ($GLOBALS['cleanupFailure'] ?? $GLOBALS['faults'][$stage]),
        $caught === null ? null : $caught->getMessage(), $GLOBALS['temporaryExists'],
        $GLOBALS['snapshot'], $GLOBALS['events']];
}
echo json_encode($results);
PHP;
        $cases = [['', 'ok', '', 'catalog bytes'], ['', 'ok', '', '']];
        foreach (['tempnam', 'write', 'chmod', 'rename'] as $stage) {
            foreach (['false', 'throw'] as $outcome) {
                $cases[] = [$stage, $outcome, '', 'catalog bytes'];
            }
        }
        // Failed cleanup remains best effort; cleanup throwables retain PHP's precedence.
        foreach (['false', 'RuntimeException', 'Error'] as $cleanup) {
            foreach (['false', 'throw'] as $outcome) {
                $cases[] = ['write', $outcome, $cleanup, 'catalog bytes'];
            }
        }
        $expected = [];
        $temporary = '/fixture/.pmss-lsio-tmp';
        foreach ($cases as [$stage, $outcome, $cleanup, $body]) {
            $events = [['tempnam', '/fixture', '.pmss-lsio-'], ['write', $temporary, $body],
                ['chmod', $temporary, 0644], ['rename', $temporary, '/fixture/catalog.php']];
            if ($stage !== '') {
                $events = array_slice($events, 0, array_search($stage, ['tempnam', 'write', 'chmod', 'rename'], true) + 1);
                if ($stage !== 'tempnam') $events[] = ['unlink', $temporary];
            }
            $message = in_array($cleanup, ['RuntimeException', 'Error'], true) ? 'cleanup failure'
                : ($outcome === 'throw' ? 'publication failure' : null);
            array_push($expected, ...array_fill(0, $outcome === 'throw' ? 2 : 1,
                [$message !== null ? null : $stage === '', true, $message,
                    $cleanup !== '', $stage === '' ? $body : 'previous', $events]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script, ['PMSS_TEST_LSIO_CLEANUP' => json_encode($cases)]));
    }
}
