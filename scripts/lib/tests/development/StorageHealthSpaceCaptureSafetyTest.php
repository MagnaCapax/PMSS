<?php
/** Verify free-space capture completeness without commands or host observations. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/TextContainerTestCase.php';
require_once __DIR__.'/../../testing/matcherFixture.php';

class StorageHealthSpaceCaptureSafetyTest extends TextContainerTestCase
{
    public function testMalformedCaptureContainersRetainUnavailableResult(): void
    {
        $this->assertSame(array_fill(0, 9, null), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$override = true;
PHP
            ."\n".FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([null, false, true, 0, 1.5, '4096', [], [0 => 'unused'], new \stdClass()] as $captures) {
    $rows[] = pmssStorageHealthSpaceParse('4096 1000 200 100 1000 900');
}
PHP)));
    }

    public function testEveryRequiredCounterRejectsMissingOrNonTextCaptures(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$override = true;
$base = [0 => 'unused', 1 => '4096', 2 => '1000', 3 => '200', 4 => '100', 5 => '1000', 6 => '900'];
PHP
            ."\n".FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (range(1, 6) as $field) {
    $captures = $base;
    unset($captures[$field]);
    if (pmssStorageHealthSpaceParse('4096 1000 200 100 1000 900') !== null) $rows[] = $field;
}
foreach (\pmssTestingFieldMutations($base, range(1, 6), [null, false, true, 0, 1.5, [], ['900']]) as [$field, $captures]) {
    if (pmssStorageHealthSpaceParse('4096 1000 200 100 1000 900') !== null) $rows[] = $field;
}
PHP)));
    }

    public function testContainersAndCounterValuesAreNeverConvertedOrConsumed(): void
    {
        $this->assertSame([true, true, false, 0, 0, 0], $this->pmssRunTextContainerFixture(
            $this->fixture().'$override = true;', '900', <<<'PHP'
foreach ($containers as $value) {
    $GLOBALS['captures'] = $value;
    if (pmssStorageHealthSpaceParse('4096 1000 200 100 1000 900') !== null) return false;
    foreach (range(1, 6) as $field) {
        $GLOBALS['captures'] = array_replace([0 => 'unused', 1 => '4096', 2 => '1000',
            3 => '200', 4 => '100', 5 => '1000', 6 => '900'], [$field => $value]);
        if (pmssStorageHealthSpaceParse('4096 1000 200 100 1000 900') !== null) return false;
    }
}
return ftell($stream) === 0;
PHP));
    }

    public function testNativeCapturesKeepMetricsZeroesAndWhitespace(): void
    {
        $this->assertSame([
            ['total_bytes' => 3686400, 'free_bytes' => 409600, 'free_percent' => 11.1, 'inode_free_percent' => 90.0],
            ['total_bytes' => 3276800, 'free_bytes' => 0, 'free_percent' => 0.0, 'inode_free_percent' => null],
            ['total_bytes' => 2, 'free_bytes' => 1, 'free_percent' => 50.0, 'inode_free_percent' => 100.0],
        ], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (["0004096 001000 000200 000100 001000 000900\r\n", "4096 1000 200 0 0 0\t\n", '1 2 1 1 1 1'] as $output) {
    $rows[] = pmssStorageHealthSpaceParse($output);
}
echo json_encode($rows, JSON_PRESERVE_ZERO_FRACTION);
PHP));
    }

    public function testIncompleteCaptureWarnsAndLaterMountIsStillCollected(): void
    {
        $this->assertSame([
            ['timestamp' => 'fixture', 'kind' => 'fs', 'device' => '/fixture/mount',
                'severity' => 'warn', 'flags' => ['space_unreadable'], 'metrics' => []],
            ['timestamp' => 'fixture', 'kind' => 'fs', 'device' => '/',
                'severity' => 'ok', 'flags' => [], 'metrics' => ['total_bytes' => 3686400,
                    'free_bytes' => 409600, 'free_percent' => 11.1, 'inode_free_percent' => 90.0]],
        ], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
// Missing the inode-free capture must not produce partial free-space metrics.
$captures = [0 => 'unused', 1 => '4096', 2 => '1000', 3 => '200', 4 => '100', 5 => '1000'];
$calls = 0;
$capture = static function ($command, $timeout) use (&$calls) {
    $GLOBALS['override'] = ++$calls === 1;
    return ['rc' => 0, 'stdout' => '4096 1000 200 100 1000 900'];
};
echo json_encode(pmssStorageHealthSnapshotSpace('fixture', ['/fixture/mount', '/'], $capture), JSON_PRESERVE_ZERO_FRACTION);
PHP));
    }

    public function testMatcherThrowablesRetainTheirIdentity(): void
    {
        $this->assertSame([true, true], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode(array_column(operationFaultRows(['match' => 'matcher fault'],
    __NAMESPACE__.'\\pmssStorageHealthSpaceParse', ['4096 1000 200 100 1000 900']), 1));
PHP));
    }

    /** Intercept scripts/lib/storageHealth/space.php matching beside native numeric decoding. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('StorageHealthSpaceCaptureFixture', 'scripts/lib/storageHealth/space.php',
            '$override = false;'
            .\pmssTestingMatcherCaptureSource('$GLOBALS[\'override\']', "fault('match');"),
            ['fault', 'operationFaultRows']);
    }
}
