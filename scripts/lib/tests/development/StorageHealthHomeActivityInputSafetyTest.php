<?php
/** Verify supplied home-RAID activity records in both delivery trees without host observations. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class StorageHealthHomeActivityInputSafetyTest extends TestCase
{
    public function testMalformedRowsAndTextCannotConvertObjectsOrConsumeStreams(): void
    {
        $body = <<<'PHP'
$observed = \pmssTestingTextContainerCapture('md1', static function ($containers, $stream) {
    $values = array_merge([null, false, true, 0, 1, -1, 1.5, INF, NAN], array_values($containers));
    $results = [];
    foreach ($values as $bad) {
        foreach ([$bad, ['array' => $bad, 'resync' => 'recovery = 7.5%'],
            ['array' => 'md1', 'resync' => $bad]] as $entry) {
            $results[] = pmssStorageHealthHomeRaidActivity('/fixture/mounts', [$entry]);
            // A rejected row must not hide a later independently valid notice.
            $results[] = pmssStorageHealthHomeRaidActivity('/fixture/mounts', [$entry,
                ['array' => 'md1', 'flags' => ['degraded']]]) === ['array' => 'md1', 'flags' => ['degraded']];
        }
        $results[] = pmssStorageHealthHomeRaidActivity('/fixture/mounts', [
            ['array' => 'md1', 'resync' => $bad, 'flags' => ['degraded']],
        ]) === ['array' => 'md1', 'flags' => ['degraded']];
    }
    return [count($results), count(array_filter($results, static function ($value) { return $value !== null && $value !== true; })),
        ftell($stream)];
});
echo json_encode($observed);
PHP;
        foreach ($this->sources() as $path) {
            $this->assertSame([[126, 0, 0], true, false, 0, 0, 0],
                $this->pmssRunInlinePhpJson($this->fixture($path).$body), $path);
        }
    }

    public function testNulActivityCannotBecomeARecoveryNoticeAfterTrimming(): void
    {
        $body = <<<'PHP'
$results = [];
foreach (\pmssTestingNulInsertions('recovery = 7.5% finish=60.0min speed=2000K/sec') as $bad) {
    $entry = ['array' => 'md1', 'resync' => $bad];
    $results[] = pmssStorageHealthHomeRaidActivity('/fixture/mounts', [$entry]) === null;
    $results[] = pmssStorageHealthHomeRaidActivity('/fixture/mounts', [
        $entry + ['flags' => ['degraded']],
    ]) === ['array' => 'md1', 'flags' => ['degraded']];
    $results[] = pmssStorageHealthHomeRaidActivity('/fixture/mounts', [
        ['array' => 'md1', 'flags' => ['degraded']], $entry,
    ]) === ['array' => 'md1', 'flags' => ['degraded']];
}
echo json_encode([count($results) > 0, !in_array(false, $results, true)]);
PHP;
        foreach ($this->sources() as $path) {
            $this->assertSame([true, true], $this->pmssRunInlinePhpJson($this->fixture($path).$body), $path);
        }
    }

    public function testValidRecordsKeepPayloadOrderFallbacksAndActivityPrecedence(): void
    {
        $body = <<<'PHP'
$degraded = ['array' => 'md1', 'flags' => ['degraded']];
$activity = ['array' => 'md1', 'resync' => " \trecovery = 7.5% finish=60.0min speed=2000K/sec\r\n"];
$summary = ['operation' => 'recovery', 'progress' => '7.5%', 'eta' => '60.0min', 'speed' => '2000K/sec', 'array' => 'md1'];
$cases = [[[], null], [[['array' => 'md1']], null], [[['array' => 'md1', 'resync' => null]], null],
    [[['array' => 'md0', 'resync' => 'check = 50%']], null], [[$degraded], $degraded],
    [[array_replace($degraded, ['resync' => null])], $degraded],
    [[array_replace($degraded, ['resync' => 'unrecognized'])], $degraded],
    [[$activity], $summary], [[$degraded, $activity], $summary], [[$activity, $degraded], $summary],
    [[array_replace($activity, ['flags' => ['degraded', 'rebuild_in_progress']])], $summary],
    [[$activity, ['array' => 'md1', 'resync' => 'check = 50%']], $summary]];
$results = [];
foreach ($cases as [$entries, $expected]) {
    $results[] = pmssStorageHealthHomeRaidActivity('/fixture/mounts', $entries) === $expected;
}
echo json_encode($results);
PHP;
        foreach ($this->sources() as $path) {
            $this->assertSame(array_fill(0, 12, true),
                $this->pmssRunInlinePhpJson($this->fixture($path).$body), $path);
        }
    }

    /** Keep operator and customer readers independent while running the same boundary cases. */
    private function sources(): array
    {
        return ['scripts/lib/storageHealth/raidHome.php', 'etc/skel/www/storageHealthRaid.php'];
    }

    /** Only the mount reader and canonical lookup are intercepted; parsing uses the shipped helper. */
    private function fixture(string $path): string
    {
        $script = 'namespace StorageHomeActivityInputFixture;'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/storageHealth/common.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/processFixture.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('etc/skel/www/storageHealthRaidDisplay.php'), true).';'.<<<'PHP'
function file($path, $flags) {
    if ($path !== '/fixture/mounts' || $flags !== FILE_IGNORE_NEW_LINES) throw new \RuntimeException('Unexpected mount read');
    return ['/dev/md1 /home ext4 rw 0 0'];
}
function realpath($path) { return false; }
function pmssCustomerFileRead($path, $allowProc) { throw new \RuntimeException('Unexpected snapshot read'); }
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace($path, 'StorageHomeActivityInputFixture');
    }
}
