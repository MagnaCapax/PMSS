<?php
/** Verify home-array observation evidence, faults and early refusals without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/TextContainerEvidenceTestTrait.php';
require_once __DIR__.'/../../testing/matcherFixture.php';

final class StorageHealthHomeArrayMatcherSafetyTest extends TextContainerTestCase
{
    use TextContainerEvidenceTestTrait;
    public function testMalformedCapturesRemainUnknownWithoutConversions(): void
    {
        $this->assertSame([[], true, false, 0, 0, 0],
            $this->pmssRunTextContainerRowsFixture($this->fixture(), 'md7', <<<'PHP'
    // Both the capture row and its selected group must have native shapes.
    $cases = ['', 'md7'];
    foreach (array_merge([null, false, true, 0, 1, -1, 1.5, INF, NAN], $containers) as $value) {
        array_push($cases, $value, [0 => '/md7'], [1 => $value]);
    }
    foreach ($cases as $index => $GLOBALS['captures']) {
        [$result, $events] = operationObserve(__NAMESPACE__.'\\pmssStorageHealthHomeArrayResolve');
        if ($result !== null || $events !== $GLOBALS['expectedEvents']) $rows[] = $index;
    }
    if (!is_resource($stream) || ftell($stream) !== 0) $rows[] = 'consumed capture stream';
PHP));
    }

    public function testNonSuccessStatusesCannotAuthorizePlausibleCaptures(): void
    {
        $this->pmssAssertObservationEvidence($this->fixture(), <<<'PHP'
$captures = [0 => '/md7', 1 => 'md7'];
// Plausible leftover captures do not override the match status.
foreach ([0, false, null, true, '1', 1.0, 2, -1, [], [1], 'matched'] as $index => $status) {
    [$result, $events] = operationObserve(__NAMESPACE__.'\\pmssStorageHealthHomeArrayResolve');
    if ($result !== null || $events !== $expectedEvents) $rows[] = $index;
}
PHP);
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
        $events = [['read', '/proc/mounts', FILE_IGNORE_NEW_LINES], ['canonical', '/dev/md1'], ['match', '/dev/md7']];
        $expected = [];
        foreach ([18, 6, 2] as $index => $count) {
            $expected = array_merge($expected, array_fill(0, $count, [null, true, array_slice($events, 0, $index + 1)]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['read', 'canonical', 'match'] as $phase) foreach (caseKinds([$phase => 'observation fault']) as $kind) {
    $original = $GLOBALS['faults'][$phase];
    $pending = [null, new \RuntimeException('pending fault'), new \Error('pending fault')];
    // Arm later boundaries independently, including mixed throwable families.
    foreach ($phase === 'read' ? $pending : [null] as $canonicalFault)
    foreach ($phase !== 'match' ? $pending : [null] as $matchFault) {
        $GLOBALS['faults'] = [$phase => $original] + ['canonical' => $canonicalFault, 'match' => $matchFault];
        [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\pmssStorageHealthHomeArrayResolve');
        $rows[] = [$result, $caught === $original, $events];
    }
}
PHP)));
    }

    public function testRejectedObservationsStopBeforePendingLaterFaults(): void
    {
        $this->pmssAssertObservationEvidence($this->fixture(), <<<'PHP'
$row = '/dev/md1 /home ext4 rw 0 0';
$phases = ['read', 'canonical', 'match'];
// Every refusal must retain null without observing any later boundary.
$cases = [["/fixture/mounts\0", [$row], '/dev/md7', 0]];
foreach ([null, false, 'table', [], [null, $row], [$row, null], ["\0", $row], [$row, "\0"],
    ['/dev/md1 /other ext4 rw 0 0']] as $table) $cases[] = ['/proc/mounts', $table, '/dev/md7', 1];
foreach ([null, true, 1, [], "/dev/md7\0"] as $value) $cases[] = ['/proc/mounts', [$row], $value, 2];
foreach ($cases as $index => [$path, $mounts, $canonical, $observations]) {
    foreach (caseKinds(array_slice($phases, $observations)) as $kind) {
        [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\pmssStorageHealthHomeArrayResolve', [$path]);
        if ($result !== null || $caught !== null || $events !== array_slice($expectedEvents, 0, $observations)) {
            $rows[] = [$index, $kind];
        }
    }
}
PHP);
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
    return observe(['read', $path, $flags], $GLOBALS['mounts'], 'read');
}
function realpath($path) { return observe(['canonical', $path], $GLOBALS['canonical'], 'canonical'); }
$mounts = ['/dev/md1 /home ext4 rw 0 0'];
$canonical = '/dev/md7';
$expectedEvents = [['read', '/proc/mounts', FILE_IGNORE_NEW_LINES], ['canonical', '/dev/md1'], ['match', '/dev/md7']];
PHP
            , ['observe', 'operationObserve', 'caseKinds', 'operationCaptureObserve']);
    }
}
