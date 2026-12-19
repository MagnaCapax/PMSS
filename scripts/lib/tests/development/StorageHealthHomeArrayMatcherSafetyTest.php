<?php
/** Verify home-array matcher captures and statuses without filesystem access. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/TextContainerTestCase.php';
require_once __DIR__.'/../../testing/matcherFixture.php';

final class StorageHealthHomeArrayMatcherSafetyTest extends TextContainerTestCase
{
    public function testMalformedCapturesRemainUnknownWithoutConversions(): void
    {
        $this->assertSame([[], true, false, 0, 0, 0],
            $this->pmssRunTextContainerFixture($this->fixture(), 'md7', <<<'PHP'
    $values = array_merge([null, false, true, 0, 1, -1, 1.5, INF, NAN], $containers);
    // Both the capture row and its selected group must have native shapes.
    $cases = ['', 'md7'];
    foreach ($values as $value) {
        array_push($cases, $value, [0 => '/md7'], [1 => $value]);
    }
    $failures = [];
    foreach ($cases as $index => $captures) {
        $GLOBALS['captures'] = $captures;
        [$result, $events] = operationObserve(__NAMESPACE__.'\\pmssStorageHealthHomeArrayResolve');
        if ($result !== null || $events !== $GLOBALS['expectedEvents']) $failures[] = $index;
    }
    if (!is_resource($stream) || ftell($stream) !== 0) $failures[] = 'consumed capture stream';
    return $failures;
PHP));
    }

    public function testNonSuccessStatusesCannotAuthorizePlausibleCaptures(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$captures = [0 => '/md7', 1 => 'md7'];
PHP
            ."\n".FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
// Plausible leftover captures do not override the match status.
foreach ([0, false, null, true, '1', 1.0, 2, -1, [], [1], 'matched'] as $index => $status) {
    [$result, $events] = operationObserve(__NAMESPACE__.'\\pmssStorageHealthHomeArrayResolve');
    if ($result !== null || $events !== $expectedEvents) $rows[] = $index;
}
PHP)));
    }

    public function testNativeMatchingKeepsCanonicalAndDirectDeviceSelection(): void
    {
        $this->assertSame(['md7', 'md1', 'md1', 'md1', null, null],
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
// False and falsey canonical results keep the existing direct-device fallback.
foreach (['/dev/md7', false, '', '0', '/dev/vda1', '/dev/md/home'] as $canonical) {
    $rows[] = pmssStorageHealthHomeArrayResolve();
}
PHP)));
    }

    public function testMatcherThrowablesRetainIdentityAndObservationOrder(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
// Both throwable families must escape as the original object after the same probes.
foreach (caseKinds(['match' => 'matcher fault']) as $kind) {
    [[$result, $caught], $events] = operationObserve('pmssTestingOperationCapture',
        [__NAMESPACE__.'\\pmssStorageHealthHomeArrayResolve', []]);
    if ($result !== null || $caught !== $GLOBALS['faults']['match'] || $events !== $expectedEvents) $rows[] = $kind;
}
PHP)));
    }

    /** Intercept scripts/lib/storageHealth/raidHome.php observations while running the real resolver. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('StorageHomeArrayMatcherFixture', 'scripts/lib/storageHealth/raidHome.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/storageHealth/common.php'), true).';'
            .\pmssTestingMatcherNativeSource(<<<'PHP'
if (array_key_exists('captures', $GLOBALS)) $matches = $GLOBALS['captures'];
// Native matching supplies valid controls before either observation is overridden.
return observe(['match', $subject], array_key_exists('status', $GLOBALS) ? $GLOBALS['status'] : $result, 'match');
PHP
            ).<<<'PHP'
function file($path, $flags) {
    return observe(['read', $path, $flags], ['/dev/md1 /home ext4 rw 0 0'], 'read');
}
function realpath($path) { return observe(['canonical', $path], $GLOBALS['canonical'], 'canonical'); }
$canonical = '/dev/md7';
$expectedEvents = [['read', '/proc/mounts', FILE_IGNORE_NEW_LINES], ['canonical', '/dev/md1'], ['match', '/dev/md7']];
PHP
            , ['observe', 'operationObserve', 'caseKinds']);
    }
}
