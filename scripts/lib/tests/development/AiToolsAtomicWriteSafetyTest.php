<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

/** File publication boundaries without creating files or installing AI tools. */
class AiToolsAtomicWriteSafetyTest extends TestCase
{
    public function testDestinationGuardsAndPublicationKeepTheirContracts(): void
    {
        $script = \PMSS\Testing\ProcessFixture\source('AiToolsAtomicWriteFixture', ['caseKinds']).<<<'PHP'
function observe($stage, array $args = []) {
    return \PMSS\Testing\ProcessFixture\observe([$stage, $args], $GLOBALS['case'] !== $stage.'-false', $stage);
}
function tempnam($directory, $prefix) {
    if (!observe('allocate', [$directory, $prefix])) return false;
    $GLOBALS['temporary'] = $GLOBALS['case'] === 'other-directory'
        ? '/fallback/candidate' : $directory.'/.pmss-codex-candidate';
    return $GLOBALS['temporary'];
}
function pmssFileWriteComplete($path, $content) {
    return observe('write', [$path, $content]);
}
function chmod($path, $mode) { return observe('mode', [$path, $mode]); }
function chown($path, $owner) { return observe('owner', [$path, $owner]); }
function chgrp($path, $group) { return observe('group', [$path, $group]); }
function rename($from, $to) {
    if (!observe('publish', [$from, $to])) return false;
    $GLOBALS['temporary'] = null;
    return true;
}
function is_file($path) { observe('inspect', [$path]); return $GLOBALS['temporary'] === $path; }
function unlink($path) { observe('remove', [$path]); $GLOBALS['temporary'] = null; return true; }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/update/apps/aiToolsCodex.php', 'AiToolsAtomicWriteFixture');
        $script .= <<<'PHP'
$results = [];
foreach (json_decode(getenv('PMSS_TEST_AI_ATOMIC_WRITE'), true) as [$path, $case, $fault])
foreach (caseKinds([$fault => 'publication fault'], $fault !== '') as $type) {
    $GLOBALS['case'] = $case;
    $GLOBALS['temporary'] = null;
    [$result, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\pmssAiToolsCodexAtomicWrite', [$path, "payload\0bytes\n", 0750, 17, 23]);
    $results[] = [$result, $caught === $GLOBALS['faults'][$fault], $GLOBALS['events'], $GLOBALS['temporary']];
}
echo json_encode($results);
PHP;
        $cases = [];
        foreach (['', "\0", "\0/fixture/tool", "/fixture/to\0ol", "/fixture/tool\0",
            "/fixture/tool\0suffix", "/fixt\0ure/tool"] as $path) {
            $cases[] = [$path, 'invalid', ''];
        }
        // Valid path bytes and binary payloads are not normalized by the writer.
        foreach (['/fixture/tool', '/fixture/tool with spaces', "/fixture/tool\n", './tool'] as $path) {
            $cases[] = [$path, 'ok', ''];
        }
        foreach (['allocate', 'write', 'mode', 'owner', 'group', 'publish'] as $stage) {
            $cases[] = ['/fixture/tool', $stage.'-false', ''];
            $cases[] = ['/fixture/tool', 'ok', $stage];
        }
        $cases[] = ['/fixture/tool', 'other-directory', ''];
        $expected = [];
        foreach ($cases as [$path, $case, $fault]) {
            if ($case === 'invalid') {
                // Even an allocation attempt would be an observable boundary violation.
                $expected[] = [false, true, [], null];
                continue;
            }
            $directory = dirname($path);
            $temporary = $case === 'other-directory' ? '/fallback/candidate' : $directory.'/.pmss-codex-candidate';
            $operations = [
                ['allocate', [$directory, '.pmss-codex-']],
                ['write', [$temporary, "payload\0bytes\n"]],
                ['mode', [$temporary, 0750]],
                ['owner', [$temporary, 17]],
                ['group', [$temporary, 23]],
                ['publish', [$temporary, $path]],
            ];
            $events = [];
            foreach ($operations as $operation) {
                $events[] = $operation;
                if ($fault === $operation[0] || $case === $operation[0].'-false'
                    || ($case === 'other-directory' && $operation[0] === 'allocate')) break;
            }
            $allocated = $case !== 'allocate-false' && $fault !== 'allocate';
            if ($allocated) {
                $events[] = ['inspect', [$temporary]];
                if ($case !== 'ok' || $fault !== '') $events[] = ['remove', [$temporary]];
            }
            array_push($expected, ...array_fill(0, $fault === '' ? 1 : 2,
                [$fault !== '' ? null : $case === 'ok', true, $events, null]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script, ['PMSS_TEST_AI_ATOMIC_WRITE' => json_encode($cases)]));
    }
}
