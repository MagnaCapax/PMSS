<?php
/** Verify discovery path evidence in scripts/lib/rootCleanup/collect.php without host filesystem access. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';

class RootCleanupGlobEvidenceSafetyTest extends InputObservationTestCase
{
    /** A failed or malformed glob cannot trigger even a read-only path probe. */
    public function testMalformedDiscoveryContainersStopBeforeFilesystemProbes(): void
    {
        $rows = $this->fixture(<<<'PHP'
foreach (['atop', 'scratch'] as $kind) {
    $path = $paths[$kind];
    foreach ([null, false, true, 0, 1.5, $path, new \stdClass(), new \ArrayIterator([$path])] as $value) {
        $rows[] = collect($kind, $value);
    }
}
PHP
        );
        $this->assertSame(array_merge(array_fill(0, 8, [[], [['glob', '/var/log/atop/atop_*']]]),
            array_fill(0, 8, [[], [['glob', '/var/tmp/mkinitramfs_*']]])), $rows);
    }

    /** Skip only the corrupt entry, keeping the surrounding paths and probe sequence. */
    public function testMalformedRowsDoNotHideValidNeighboursOrInvokeConversionHooks(): void
    {
        $rows = $this->fixture(<<<'PHP'
foreach (['atop', 'scratch'] as $kind) {
    $first = $paths[$kind].'2'; $second = $paths[$kind].'1';
    $object = \pmssTestingStringableValue($first, new \Error('conversion'));
    $events = [['glob', $kind === 'atop' ? '/var/log/atop/atop_*' : '/var/tmp/mkinitramfs_*']];
    foreach ([$first, $second] as $path) {
        foreach ($kind === 'atop' ? ['file', 'mtime', 'realpath', 'size'] : ['realpath', 'file', 'size'] as $phase) $events[] = [$phase, $path];
    }
    $expected = [[$first => 9, $second => 9], $events];
    // Test corruption before, between and after intact neighbours.
    foreach ([null, false, true, 0, 1.5, [], [$first], new \stdClass(), $object] as $bad) {
        foreach ([[$bad, $first, $second], [$first, $bad, $second], [$first, $second, $bad]] as $listing) {
            $rows[] = collect($kind, $listing) === $expected && $object->calls === 0;
        }
    }
}
PHP
        );
        $this->assertSame(array_fill(0, 54, true), $rows);
    }

    /** No byte position may hide corruption from the selector gate. */
    public function testEmptyAndNulSelectorsStopBeforeFilesystemProbes(): void
    {
        $rows = $this->fixture(<<<'PHP'
foreach (['atop', 'scratch'] as $kind) {
    foreach (array_merge([''], iterator_to_array(\pmssTestingNulInsertions($paths[$kind]))) as $path) {
        [$result, $events] = collect($kind, [$path]);
        $rows[] = $result === [] && count($events) === 1 && $events[0][0] === 'glob';
    }
}
PHP
        );
        $this->assertSame(array_fill(0, strlen('/var/log/atop/atop_fixture') + strlen('/var/tmp/mkinitramfs_fixture') + 4, true), $rows);
    }

    /** Stringable objects must not manufacture a whitelisted resolution. */
    public function testMalformedAtopResolutionCannotReachSizeLookup(): void
    {
        $rows = $this->fixture(<<<'PHP'
$path = $paths['atop'];
$object = \pmssTestingStringableValue($path, new \Error('conversion'));
foreach ([null, false, true, 0, 1.5, [], [$path], new \stdClass(), $object, '', $path."\0", "\0".$path] as $real) {
    $rows[] = collect('atop', [$path], ['real' => $real]);
}
$rows[] = $object->calls;
PHP
        );
        $path = '/var/log/atop/atop_fixture';
        $expected = array_fill(0, 12, [[], [['glob', '/var/log/atop/atop_*'], ['file', $path],
            ['mtime', $path], ['realpath', $path]]]);
        $expected[] = 0;
        $this->assertSame($expected, $rows);
    }

    /** Native paths keep zero sizes, first-insertion order and existing refusals. */
    public function testValidDiscoveryRetainsOrderDuplicatesMetadataAndPathGuards(): void
    {
        $rows = $this->fixture(<<<'PHP'
foreach (['atop', 'scratch'] as $kind) {
    $first = $paths[$kind].'2'; $second = $paths[$kind].'1';
    $rows[] = collect($kind, [$first, $second, $first])[0] === [$first => 9, $second => 9];
    $rows[] = collect($kind, [$first], ['size' => 0])[0] === [$first => 0];
    $rows[] = collect($kind, [$first], ['real' => '/etc/fixture'])[0] === [];
    $rows[] = collect($kind, [])[0] === [];
}
// The ordinary timestamp equals the inclusive cutoff; one second newer is refused.
$rows[] = collect('atop', [$paths['atop']], ['mtime' => 13601])[0] === [];
$rows[] = collect('atop', [$paths['atop']], ['file' => false])[0] === [];
PHP
        );
        $this->assertSame(array_fill(0, 10, true), $rows);
    }

    /** Both throwable families still propagate from each reachable filesystem phase. */
    public function testProbeThrowablesKeepTheirIdentity(): void
    {
        $rows = $this->fixture(<<<'PHP'
foreach (['atop' => ['glob', 'file', 'mtime', 'realpath', 'size'], 'scratch' => ['glob', 'realpath', 'file', 'size']] as $kind => $phases) {
    foreach ($phases as $phase) {
        foreach ([new \RuntimeException('probe'), new \Error('probe')] as $fault) {
            try { collect($kind, [$paths[$kind]], ['faults' => [$phase => $fault]]); $rows[] = false; }
            catch (\Throwable $caught) { $rows[] = $caught === $fault; }
        }
    }
}
PHP
        );
        $this->assertSame(array_fill(0, 18, true), $rows);
    }

    /** Exercise both collectors and the existing scratch policy with all filesystem calls intercepted. */
    private function fixture(string $body): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssInputObservationFixture('RootCleanupGlobEvidenceFixture',
            'scripts/lib/rootCleanup/collect.php', <<<'PHP'
// Native observations are supplied in memory, including malformed return types.
function glob($pattern) { return observe(['glob', $pattern], $GLOBALS['listing'], 'glob'); }
function realpath($path) {
    $real = array_key_exists('real', $GLOBALS['options']) ? $GLOBALS['options']['real'] : $path;
    return observe(['realpath', $path], $real, 'realpath');
}
function is_file($path) { return observe(['file', $path], $GLOBALS['options']['file'] ?? true, 'file'); }
function filemtime($path) { return observe(['mtime', $path], $GLOBALS['options']['mtime'] ?? 13600, 'mtime'); }
function filesize($path) { return observe(['size', $path], $GLOBALS['options']['size'] ?? 9, 'size'); }
// A regression must fail rather than fall through to real host probes or commands.
function is_dir($path) { throw new \RuntimeException('unexpected directory probe'); }
function shell_exec($command) { throw new \RuntimeException('unexpected command'); }
function collect($kind, $listing, array $options = []) {
    // Reset each scenario independently while retaining the supplied throwable itself.
    $GLOBALS['listing'] = $listing; $GLOBALS['options'] = $options; $GLOBALS['faults'] = $options['faults'] ?? [];
    return operationObserve(__NAMESPACE__.'\\'.($kind === 'atop'
        ? 'pmssSafeRootCleanupCollectAtopLogs' : 'pmssSafeRootCleanupCollectDistUpgradeTmp'), $kind === 'atop' ? [1, 100000] : []);
}
$paths = ['atop' => '/var/log/atop/atop_fixture', 'scratch' => '/var/tmp/mkinitramfs_fixture'];
PHP
            , ['observe', 'operationObserve'], ['policy.php']).FunctionObservationTestCase::pmssObservationRowsSource($body));
    }
}
