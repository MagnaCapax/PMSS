<?php
/** Verify cleanup candidate validation before metadata probes and destructive operations. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/booleanFixture.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';

class RootCleanupCandidateInputSafetyTest extends InputObservationTestCase
{
    /** Missing or non-array classes must not be iterated, converted or inspected. */
    public function testMalformedClassMapsAreEmptyWithoutConsumingResources(): void
    {
        $this->assertSame([true, true, 0], $this->fixture(\pmssTestingJsonReportSource(<<<'PHP'
$stream = fopen('php://memory', 'w+');
$object = new class extends \ArrayObject {
    public function getIterator(): \Iterator { throw new \Error('unexpected iteration'); }
    public function __toString(): string { throw new \Error('unexpected conversion'); }
};
foreach ([null, false, true, 0, 1, 1.5, '', 'candidates', $object, $stream] as $map) {
    foreach (['rotated_logs', 'atop_logs', 'distupgrade_tmp'] as $kind) {
        [$freed, $events] = candidateObserve($kind, $map);
        $valid = $freed === $emptyFreed && $events === $canonical && $valid;
    }
}
$valid = pmssSafeRootCleanupApply([], 200) === $emptyFreed && $valid;
PHP, '[$valid, is_resource($stream), ftell($stream)]', '$valid = true;').'fclose($stream);'));
    }

    /** Unknown or negative bytes cannot authorize deletion; later usable entries survive. */
    public function testMalformedByteCountsSkipOnlyTheAffectedCandidate(): void
    {
        $this->assertSame([true, true, 0], $this->fixture(\pmssTestingJsonReportSource(<<<'PHP'
$stream = fopen('php://memory', 'w+');
$trap = \pmssTestingStringableValue('', new \Error('unexpected conversion'));
foreach ([null, false, true, -1, 0.0, 7.5, INF, -INF, NAN, '', '0', '7', [], [7], $trap, $stream] as $size) {
    foreach (['rotated_logs', 'atop_logs', 'distupgrade_tmp', 'security'] as $kind) {
        $valid = candidateMatches($kind, ['/fixture/rejected' => $size, '/fixture/kept' => 7], 7) && $valid;
    }
}
PHP, '[$valid, is_resource($stream), ftell($stream)]', '$valid = true;').'fclose($stream);'));
    }

    /** Refuse integer, empty and corrupt keys before even the security age comparator. */
    public function testMalformedPathsNeverReachFilesystemOperations(): void
    {
        $this->assertSame([true], $this->fixture(\pmssTestingBooleanChecksSource(<<<'PHP'
foreach ([0, 1, -1, '', "\0/fixture/rejected", "/fixture/\0rejected", "/fixture/rejected\0"] as $path) {
    foreach (['rotated_logs', 'atop_logs', 'distupgrade_tmp', 'security'] as $kind) {
        foreach ([[$path => 9, '/fixture/kept' => 7], ['/fixture/kept' => 7, $path => 9]] as $map) {
            $valid = candidateMatches($kind, $map, 7) && $valid;
        }
    }
}
PHP)));
    }

    /** Zero-byte and largest native counts retain exact accounting and warning bytes. */
    public function testNativeCountsKeepCanonicalCommandsAndRemovalResults(): void
    {
        $this->assertSame([true], $this->fixture(\pmssTestingBooleanChecksSource(<<<'PHP'
foreach ([0, 1, 7, PHP_INT_MAX] as $size) {
    foreach (['rotated_logs', 'atop_logs', 'distupgrade_tmp', 'security'] as $kind) {
        $valid = candidateMatches($kind, ['/fixture/kept' => $size], $size) && $valid;
    }
}
PHP)));
    }

    /** Filtering retains discovery order, while security logs retain their independent age order. */
    public function testValidNeighboursKeepTheirRemovalOrder(): void
    {
        $this->assertSame([true, true], $this->fixture(\pmssTestingJsonReportSource(<<<'PHP'
foreach (['rotated_logs', 'atop_logs', 'distupgrade_tmp'] as $kind) {
    [$freed, $events] = candidateObserve($kind, ['/fixture/second' => 0, '/fixture/first' => 7]);
    $paths = array_column(array_filter($events, static function ($event) {
        return in_array($event[0], ['guard', 'scratch-guard', 'unlink', 'exists'], true);
    }), 1);
    $valid = $freed === array_replace($emptyFreed, [$kind => 7])
        && $paths === ['/fixture/second', '/fixture/second', '/fixture/first', '/fixture/first'] && $valid;
}
$GLOBALS['mtimes'] = ['/fixture/first' => 20, '/fixture/second' => 10];
[$removed] = candidateObserve('security', ['/fixture/first' => 7, '/fixture/second' => 0]);
PHP, '[$valid, $removed === [\'/fixture/second\' => [0, 10], \'/fixture/first\' => [7, 20]]]', '$valid = true;')));
    }

    /** Intercept scripts/lib/rootCleanup/apply.php effects; no command or host probe can run. */
    private function fixture(string $body): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssInputObservationFixture('RootCleanupCandidateFixture',
            'scripts/lib/rootCleanup/apply.php', <<<'PHP'
function pmssSafeRootCleanupPathBytes($path) { return observe(['bytes', $path], 100, 'bytes'); }
function shell_exec($command) { return observe(['command', $command], null, 'command'); }
function pmssSafeRootCleanupIsDeletableFile($path) { return observe(['guard', $path], true, 'guard'); }
function pmssSafeRootCleanupIsDistUpgradeTmp($path) { return observe(['scratch-guard', $path], true, 'guard'); }
function unlink($path) { return observe(['unlink', $path], true, 'unlink'); }
function file_exists($path) { return observe(['exists', $path], false, 'exists'); }
function filemtime($path) { return observe(['mtime', $path], $GLOBALS['mtimes'][$path] ?? 10, 'mtime'); }
function disk_free_space($path) { return observe(['space', $path], 50, 'space'); }
function pmssSafeRootCleanupRootUsePct($free, $total) { return 95; }
function date($format, $time) { return 'fixture-time'; }
function pmssCliReturnWithStderr($message, $rc) { observe(['warning', $message, $rc], null, 'warning'); }
$emptyFreed = ['apt_cache' => 0, 'journald' => 0, 'rotated_logs' => 0, 'atop_logs' => 0, 'distupgrade_tmp' => 0];
$canonical = [['bytes', '/var/cache/apt/archives'], ['command', 'apt-get clean 2>/dev/null'],
    ['bytes', '/var/cache/apt/archives'], ['bytes', '/var/log/journal'],
    ['command', "journalctl --vacuum-size='200M' 2>/dev/null"], ['bytes', '/var/log/journal']];
function candidateObserve($kind, $map) {
    $GLOBALS['events'] = [];
    $result = $kind === 'security' ? pmssSafeRootCleanupApplySecurityLogs($map, 90, 1000)
        : pmssSafeRootCleanupApply([$kind => $map], 200);
    return [$result, $GLOBALS['events']];
}
function candidateMatches($kind, $map, $size) {
    $path = '/fixture/kept';
    if ($kind === 'security') {
        $expected = [$path => [$size, 10]];
        $events = [['space', '/'], ['mtime', $path], ['guard', $path], ['unlink', $path], ['warning',
            "WARNING: root use 95% >= 90% after all other cleanup: removed security log {$path} ({$size} bytes, last written fixture-time)\n", 0]];
    } else {
        $expected = array_replace($GLOBALS['emptyFreed'], [$kind => $size]);
        $events = array_merge($GLOBALS['canonical'], $kind === 'distupgrade_tmp'
            ? [['scratch-guard', $path], ['command', "rm -rf '/fixture/kept' 2>/dev/null"], ['exists', $path]]
            : [['guard', $path], ['unlink', $path]]);
    }
    return candidateObserve($kind, $map) === [$expected, $events];
}
PHP, ['observe']).$body);
    }
}
