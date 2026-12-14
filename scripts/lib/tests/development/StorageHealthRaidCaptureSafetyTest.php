<?php
/** Verify RAID capture shapes without commands, devices or host observations. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/InputObservationTestCase.php';

class StorageHealthRaidCaptureSafetyTest extends InputObservationTestCase
{
    public function testMalformedContainersCannotInspectOffsetsOrCertifyFindings(): void
    {
        $this->assertSame([true, true], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$stream = fopen('php://memory', 'w+');
$object = new class extends \ArrayObject {
    public function offsetExists($key): bool { throw new \Error('unexpected offset inspection'); }
    public function __toString(): string { throw new \Error('unexpected conversion'); }
};
$valid = true;
foreach ([null, false, true, 0, 1, 1.5, '', 'capture', [], [0 => 'unused'], $object, $stream] as $capture) {
    foreach (['bitmap' => null, 'members' => null, 'array' => [], 'activity' => ['degraded']] as $target => $expected) {
        $valid = $valid && parseObserve($target) === $expected;
    }
}
$untouched = is_resource($stream) && ftell($stream) === 0;
fclose($stream);
echo json_encode([$valid, $untouched]);
PHP));
    }

    public function testMissingAndNonTextRequiredFieldsRetainUnavailableResults(): void
    {
        $this->assertSame([true], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$object = new class { public function __toString() { throw new \Error('unexpected conversion'); } };
$valid = true;
foreach (['bitmap' => [1 => 'Internal'], 'members' => [1 => '2', 2 => '2', 3 => 'UU'],
    'array' => [1 => 'md1', 2 => 'active', 3 => 'raid1', 4 => '[2/1] [U_]'],
    'activity' => [1 => 'recovery']] as $target => $base) {
    $expected = $target === 'array' ? [] : ($target === 'activity' ? ['degraded'] : null);
    $fields = $target === 'members' ? [3] : array_keys($base);
    foreach ($fields as $field) {
        $capture = $base;
        unset($capture[$field]);
        $valid = $valid && parseObserve($target) === $expected;
        foreach ([null, false, true, 0, 1, 1.5, INF, NAN, [], $object] as $value) {
            $capture = array_replace($base, [$field => $value]);
            $valid = $valid && parseObserve($target) === $expected;
        }
    }
}
echo json_encode([$valid]);
PHP));
    }

    public function testMissingMembersRemainDecisiveDespiteUnusableCounts(): void
    {
        $this->assertSame([true], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$valid = true;
foreach ([1, 2] as $field) {
    $cases = [[3 => 'UU']];
    foreach ([null, false, true, 2, 2.0, [], new \stdClass, PHP_INT_MAX.'0'] as $value) {
        $cases[] = array_replace([1 => '2', 2 => '2', 3 => 'UU'], [$field => $value]);
    }
    foreach ($cases as $capture) {
        $valid = $valid && parseObserve('members') === null;
        $capture[3] = 'U_';
        $valid = $valid && parseObserve('members') === true;
    }
}
echo json_encode([$valid]);
PHP));
    }

    public function testNativeCapturesKeepBitmapAndMemberBoundaryPolicy(): void
    {
        $this->assertSame([[true, true, false, null, null], [false, true, true, false, null, true]],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$bitmaps = $members = [];
foreach (['Internal', '/fixture/bitmap', null, '', ' '] as $value) {
    $detail = "Raid Level : raid1\r\nState : clean\r\n".($value === null ? '' : 'Intent Bitmap : '.$value);
    $bitmaps[] = parseObserve('bitmap');
}
foreach (['[2/2] [UU]', '[2/1] [UU]', '[2/2] [U_]', '[0002/02] [UU]',
    '['.PHP_INT_MAX.'0/1] [UU]', '['.PHP_INT_MAX.'0/1] [U_]'] as $membersText) $members[] = parseObserve('members');
echo json_encode([$bitmaps, $members]);
PHP));
    }

    public function testNativeArraysKeepPayloadBytesOrderAndRepeatedActivityFlags(): void
    {
        $entry = ['timestamp' => 'fixture', 'kind' => 'raid', 'array' => 'md1', 'level' => 'raid1',
            'state' => 'active', 'detail' => 'sda1[0] [2/1] [U_]', 'ok' => false, 'severity' => 'fail',
            'flags' => ['degraded', 'rebuild_in_progress', 'rebuild_in_progress'],
            'operation' => 'recovery', 'resync' => 'recovery = 7.5%'];
        $this->assertSame([[$entry], json_encode([$entry])], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$mdstat .= "\r\n recovery = 7.5%\r\n recovery = 7.5%\r\n";
$entries = parseObserve('array');
echo json_encode([$entries, json_encode($entries)]);
PHP));
    }

    public function testMatcherThrowablesRetainTheirIdentity(): void
    {
        $this->assertSame(array_fill(0, 8, true), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (caseKinds(['match' => 'matcher fault']) as $kind) {
    foreach (['bitmap', 'members', 'array', 'activity'] as $target) {
        [, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\parseObserve', [$target]);
        $rows[] = $caught === $GLOBALS['faults']['match'];
    }
}
echo json_encode($rows);
PHP));
    }

    /** Intercept scripts/lib/storageHealth/raidParse.php matching beside native parsing dependencies. */
    private function fixture(): string
    {
        return $this->pmssObservationFixture('StorageHealthRaidCaptureFixture', 'scripts/lib/storageHealth/raidParse.php', <<<'PHP'
$capture = 'native';
$detail = "Raid Level : raid1\nState : clean\nIntent Bitmap : Internal";
$membersText = '[2/2] [UU]';
$mdstat = 'md1 : active raid1 sda1[0] [2/1] [U_]';
function preg_match($pattern, $subject, &$matches = null) {
    $selected = ($GLOBALS['target'] === 'bitmap' && strpos($pattern, 'Intent Bitmap') !== false)
        || ($GLOBALS['target'] === 'members' && strpos($pattern, '([U_]+)') !== false)
        || ($GLOBALS['target'] === 'array' && strpos($pattern, '/^(md') === 0)
        || ($GLOBALS['target'] === 'activity' && strpos($pattern, 'check|resync') !== false);
    if ($selected) fault('match');
    $result = \preg_match($pattern, $subject, $matches);
    if ($selected && $GLOBALS['capture'] !== 'native') $matches = $GLOBALS['capture'];
    return $result;
}
function parseObserve($target) {
    $GLOBALS['target'] = $target;
    if ($target === 'bitmap') return pmssStorageHealthRaidBitmapParse($GLOBALS['detail']);
    if ($target === 'members') return pmssStorageHealthRaidDetailDegradedState($GLOBALS['membersText']);
    $entries = pmssStorageHealthRaidEntriesParse($GLOBALS['mdstat'].($target === 'activity' ? "\n recovery = 7.5%" : ''), 'fixture');
    return $target === 'activity' ? $entries[0]['flags'] : $entries;
}
PHP
            , ['caseKinds', 'fault']);
    }
}
