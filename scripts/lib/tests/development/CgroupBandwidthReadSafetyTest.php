<?php
/** Verify directBandwidth.php current-state reads before convergence, previews or writes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class CgroupBandwidthReadSafetyTest extends TestCase
{
    public function testMalformedReadsCannotAuthorizeCapsOrHideCorruption(): void
    {
        $script = \PMSS\Testing\ProcessFixture\source('CgroupBandwidthReadFixture', ['observe', 'operationObserve'])
            .'require '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function pmssCgroupDirectWritableFileTarget($path) { return observe('target', true); }
function file_get_contents($path) { return observe('read', $GLOBALS['raw']); }
function file_put_contents($path, $value) { return observe(['write', $value], strlen($value), 'write'); }
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        $script .= $this->pmssInlinePhpFileWriteCompleteShim();
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/cgroup/directBandwidth.php', 'CgroupBandwidthReadFixture');
        $script .= <<<'PHP'
$observed = \pmssTestingTextContainerCapture('8:0 5000000', static function ($containers, $stream) {
    $failures = [];
    // Corruption anywhere in the capture must be refused, including trim-removable edge NULs.
    $inputs = array_merge([null, false, true, 0, 5000000, 0.0, INF, NAN], array_values($containers),
        iterator_to_array(\pmssTestingNulInsertions("8:1 999\n8:0 5000000\n")));
    foreach (['read', 'write'] as $direction) foreach ([false, true] as $dry) {
        $path = '/sys/fs/cgroup/blkio/user.slice/user-1001.slice/blkio.throttle.'.$direction.'_bps_device';
        foreach ($inputs as $index => $raw) {
            $GLOBALS['raw'] = $raw;
            $actual = operationObserve(__NAMESPACE__.'\\pmssCgroupBandwidthWriteThrottle', [$path, '8:0', 5000000, $dry]);
            if ($actual !== [['ok' => false, 'reason' => 'unreadable', 'cur' => null], ['target', 'read']]
                || ftell($stream) !== 0) $failures[] = ['invalid', $direction, $dry, $index];
        }
        // Empty state is valid; whitespace and first-device precedence retain their existing handling.
        foreach ([['', false], [" \n8:1 999\n8:0 5000000 \t\n", true], ["8:0 100\n", false],
            ["8:0 5000000\n8:0 1", true], ["8:0 1\n8:0 5000000", false]] as [$raw, $matches]) {
            $GLOBALS['raw'] = $raw;
            $preview = $dry || getenv('PMSS_DRY_RUN') === '1';
            $reason = $matches ? 'already-set' : ($preview ? 'dry-run' : 'written');
            $events = ['target', 'read'];
            if ($reason === 'written') $events[] = ['write', '8:0 5000000'];
            $expected = [['ok' => true, 'reason' => $reason, 'cur' => trim($raw)], $events];
            $actual = operationObserve(__NAMESPACE__.'\\pmssCgroupBandwidthWriteThrottle', [$path, '8:0', 5000000, $dry]);
            if ($actual !== $expected) $failures[] = ['valid', $direction, $dry, $raw, $actual];
        }
    }
    return $failures;
});
echo json_encode($observed);
PHP;
        // The shared capture also checks resource ownership and all three conversion hooks.
        foreach (['0', '1'] as $environmentDryRun) {
            $this->assertSame([[], true, false, 0, 0, 0],
                $this->pmssRunInlinePhpJson($script, ['PMSS_DRY_RUN' => $environmentDryRun]));
        }
    }
}
