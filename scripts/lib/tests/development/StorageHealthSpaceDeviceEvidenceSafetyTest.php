<?php
/** Verify mount-identity evidence in scripts/lib/storageHealth/space.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

class StorageHealthSpaceDeviceEvidenceSafetyTest extends TestCase
{
    /** Intercept native stat and capture operations; keep the actual snapshot and parser. */
    private function fixture(): string
    {
        return \PMSS\Testing\ProcessFixture\source('StorageSpaceDeviceEvidenceFixture', ['observe', 'operationObserve'])
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageHealth/space.php', 'StorageSpaceDeviceEvidenceFixture')
            .<<<'PHP'
function stat($path) { return observe(['stat', $path], $GLOBALS['stats'][$path], 'stat'); }
function device($path) { return observe(['device', $path], $GLOBALS['ids'][$path], 'device'); }
function capture($command, $timeout) {
    return observe([$command, $timeout], ['rc' => 0, 'stdout' => "4096 1000 200 100 1000 900\n"], 'capture');
}
$unknown = ['timestamp' => 'fixture-time', 'kind' => 'fs', 'device' => '/home',
    'severity' => 'warn', 'flags' => ['home_not_separate_mount'], 'metrics' => []];
$root = ['timestamp' => 'fixture-time', 'kind' => 'fs', 'device' => '/',
    'severity' => 'ok', 'flags' => [], 'metrics' => [
        'total_bytes' => 3686400, 'free_bytes' => 409600,
        'free_percent' => 11.1, 'inode_free_percent' => 90.0,
    ]];
$rootCapture = ["stat -f -c '%S %b %f %a %c %d' '/'", 15];
$homeCapture = ["stat -f -c '%S %b %f %a %c %d' '/home'", 15];
$stream = \pmssTestingMemoryStreamCreate();
$object = \pmssTestingStringableValue('', new \RuntimeException('Unexpected conversion'));
// Surface notices even on paths whose native warnings are normally suppressed.
set_error_handler(static function ($severity, $message) { throw new \RuntimeException($message); });
$invalidIds = [null, false, true, 0.0, 1.5, '0', '7', [], $object, $stream];
$rows = [];
PHP;
    }

    public function testMalformedNativeMetadataCannotAuthorizeHomeSpaceProbe(): void
    {
        $script = $this->fixture().<<<'PHP'
$badStats = [false, null, true, 0, 1.5, 'stat', [], $object, $stream];
foreach ($invalidIds as $id) $badStats[] = ['dev' => $id];
foreach ($badStats as $bad) {
    foreach ([['/home' => $bad, '/' => ['dev' => 1]],
        ['/home' => ['dev' => 2], '/' => $bad], ['/home' => $bad, '/' => $bad]] as $stats) {
        $GLOBALS['stats'] = $stats;
        [$entries, $events] = operationObserve(__NAMESPACE__.'\\pmssStorageHealthSnapshotSpace',
            ['fixture-time', ['/home', '/'], __NAMESPACE__.'\\capture']);
        $rows[] = [$entries === [$unknown, $root],
            $events === [['stat', '/home'], ['stat', '/'], $rootCapture]];
    }
}
fclose($stream);
restore_error_handler();
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 57, [true, true]), $this->pmssRunInlinePhpJson($script));
    }

    public function testMalformedInjectedIdentitiesKeepWarningAndLaterMountCollection(): void
    {
        $script = $this->fixture().<<<'PHP'
foreach ($invalidIds as $bad) {
    foreach ([['/home' => $bad, '/' => 1], ['/home' => 2, '/' => $bad],
        ['/home' => $bad, '/' => $bad]] as $ids) {
        $GLOBALS['ids'] = $ids;
        [$entries, $events] = operationObserve(__NAMESPACE__.'\\pmssStorageHealthSnapshotSpace',
            ['fixture-time', ['/home', '/'], __NAMESPACE__.'\\capture', __NAMESPACE__.'\\device']);
        $rows[] = [$entries === [$unknown, $root],
            $events === [['device', '/home'], ['device', '/'], $rootCapture]];
    }
}
fclose($stream);
restore_error_handler();
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 30, [true, true]), $this->pmssRunInlinePhpJson($script));
    }

    public function testNativeIntegerIdentitiesRetainProbeOrderAndPayloads(): void
    {
        $script = $this->fixture().<<<'PHP'
foreach ([[2, 1], [0, 1], [1, 0], [-1, 0], [PHP_INT_MAX, PHP_INT_MIN], [0, 0], [7, 7]] as [$home, $system]) {
    $GLOBALS['stats'] = ['/home' => ['dev' => $home], '/' => ['dev' => $system]];
    $GLOBALS['ids'] = ['/home' => $home, '/' => $system];
    foreach (['stat', 'device'] as $probe) {
        [$entries, $events] = operationObserve(__NAMESPACE__.'\\pmssStorageHealthSnapshotSpace',
            ['fixture-time', ['/home', '/'], __NAMESPACE__.'\\capture', $probe === 'stat' ? null : __NAMESPACE__.'\\device']);
        $homeEntry = $home === $system ? $unknown : array_replace($root, ['device' => '/home']);
        $expectedEvents = [[$probe, '/home'], [$probe, '/']];
        if ($home !== $system) $expectedEvents[] = $homeCapture;
        $expectedEvents[] = $rootCapture;
        $rows[] = [$entries === [$homeEntry, $root], $events === $expectedEvents];
    }
}
fclose($stream);
restore_error_handler();
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 14, [true, true]), $this->pmssRunInlinePhpJson($script));
    }
}
