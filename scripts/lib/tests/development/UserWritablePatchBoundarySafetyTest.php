<?php
/** Exercise writable-patch refusal and failure boundaries without touching tenant files. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../update/users/filesystemPatch.php';

class UserWritablePatchBoundarySafetyTest extends FunctionObservationTestCase
{
    /** Refusal must precede transformation; nonempty zero and whitespace are still text. */
    public function testReadGatesPreventLaterEffects(): void
    {
        $this->assertSame([
            [null, ['guard'], 'legacy'],
            [null, ['guard', 'read'], 'legacy'],
            [null, ['guard', 'read'], 'legacy'],
            [null, ['guard', 'read', ['patch', '0'], ['write', 'patched']], 'patched'],
            [null, ['guard', 'read', ['patch', ' '], ['write', 'patched']], 'patched'],
        ], $this->pmssRunInlinePhpJson($this->fixture().$this->pmssObservationRowsSource(<<<'PHP'
foreach ([[false, 'legacy'], [true, null], [true, ''], [true, '0'], [true, ' ']] as [$allowed, $content]) {
    $GLOBALS['allowed'] = $allowed; $GLOBALS['content'] = $content; $GLOBALS['stored'] = 'legacy';
    [$result, $events] = operationObserve(__NAMESPACE__.'\\pmssUserPatchWritableFile', [$path, $patcher]);
    $rows[] = [$result, $events, $GLOBALS['stored']];
}
PHP)));
    }

    /** Non-string callback results are never cast or published, including stringable objects. */
    public function testInvalidResultsNeverReachPublication(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixture().$this->pmssObservationRowsSource(<<<'PHP'
$stringable = \pmssTestingStringableValue('patched');
$stream = \pmssTestingMemoryStreamCreate('unconsumed');
try {
    foreach ([null, false, true, 0, 1, -1, 0.0, 1.0, INF, NAN, [], ['patched'], new \stdClass(), $stringable, $stream] as $index => $output) {
        $GLOBALS['output'] = $output;
        [$result, $events] = operationObserve(__NAMESPACE__.'\\pmssUserPatchWritableFile', [$path, $patcher]);
        if ($result !== null || $events !== ['guard', 'read', ['patch', 'legacy']]
            || $GLOBALS['stored'] !== 'legacy' || $stringable->calls !== 0
            || !is_resource($stream) || ftell($stream) !== 0) $rows[] = $index;
    }
} finally { \fclose($stream); }
PHP)));
    }

    /** Exact callback bytes reach the writer once; false publication leaves old bytes in place. */
    public function testChangedStringsPublishOnceAndUnchangedStringsDoNothing(): void
    {
        $expected = [[null, ['guard', 'read', ['patch', 'legacy']], 'legacy']];
        foreach (['patched', '', '0', ' ', "binary\0text"] as $output) {
            foreach ([true, false] as $published) {
                $expected[] = [null, ['guard', 'read', ['patch', 'legacy'], ['write', $output]], $published ? $output : 'legacy'];
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().$this->pmssObservationRowsSource(<<<'PHP'
foreach ([['legacy', true], ['patched', true], ['patched', false], ['', true], ['', false],
    ['0', true], ['0', false], [' ', true], [' ', false], ["binary\0text", true], ["binary\0text", false]] as [$output, $published]) {
    $GLOBALS['output'] = $output; $GLOBALS['published'] = $published; $GLOBALS['stored'] = 'legacy';
    [$result, $events] = operationObserve(__NAMESPACE__.'\\pmssUserPatchWritableFile', [$path, $patcher]);
    $rows[] = [$result, $events, $GLOBALS['stored']];
}
PHP)));
    }

    /** Each boundary stops later effects and propagates the original exception or error object. */
    public function testBoundaryThrowablesKeepIdentityAndOldBytes(): void
    {
        $expected = [];
        foreach ([['guard'], ['guard', 'read'], ['guard', 'read', ['patch', 'legacy']],
            ['guard', 'read', ['patch', 'legacy'], ['write', 'patched']]] as $events) {
            array_push($expected, [null, true, $events, 'legacy'], [null, true, $events, 'legacy']);
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().$this->pmssObservationRowsSource(<<<'PHP'
foreach (['guard', 'read', 'patch', 'write'] as $phase) {
    foreach (caseKinds([$phase => 'patch boundary fault']) as $type) {
        [$result, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\pmssUserPatchWritableFile', [$path, $patcher]);
        $rows[] = [$result, $caught === $GLOBALS['faults'][$phase], $GLOBALS['events'], $GLOBALS['stored']];
    }
}
PHP)));
    }

    /** Export scripts/lib/update/users/filesystemPatch.php's real gate with in-memory dependencies. */
    private function fixture(): string
    {
        return $this->pmssObservationFunctionsFixture('UserWritablePatchBoundaryFixture', ['pmssUserPatchWritableFile'],
            'require_once '.var_export(__DIR__.'/../../testing/inputFixture.php', true).';'.<<<'PHP'
$GLOBALS['allowed'] = $GLOBALS['published'] = true;
$GLOBALS['content'] = $GLOBALS['stored'] = 'legacy';
$GLOBALS['output'] = 'patched';
$path = '/fixture/home/fixtur01/www/legacy.php';
// Every dependency verifies the destination so a bad forwarded path cannot pass silently.
function verifyPath($path) {
    if ($path !== '/fixture/home/fixtur01/www/legacy.php') throw new \RuntimeException('unexpected fixture path');
}
function pmssUserPathWithinHomeRoot($path) {
    verifyPath($path);
    return observe('guard', $GLOBALS['allowed']);
}
function pmssReadRegularFileContents($path) {
    verifyPath($path);
    return observe('read', $GLOBALS['content']);
}
function pmssReplaceUserFilePreservingMetadata($path, $content) {
    verifyPath($path);
    observe(['write', $content], null, 'write');
    if ($GLOBALS['published']) $GLOBALS['stored'] = $content;
    return $GLOBALS['published'];
}
$patcher = static function ($content) { return observe(['patch', $content], $GLOBALS['output'], 'patch'); };
PHP
            , ['observe', 'caseKinds', 'operationObserve']);
    }
}
