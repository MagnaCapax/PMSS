<?php
/** Verify supplied home-RAID activity records in both delivery trees without host observations. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/TextContainerTestCase.php';
require_once __DIR__.'/../../testing/booleanFixture.php';
require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';

class StorageHealthHomeActivityInputSafetyTest extends TextContainerTestCase
{
    /** Keep operator and customer readers independent while running the same boundary cases. */
    private const SOURCES = ['scripts/lib/storageHealth/raidHome.php', 'etc/skel/www/storageHealthRaid.php'];

    public function testMalformedRowsAndTextCannotConvertObjectsOrConsumeStreams(): void
    {
        foreach (self::SOURCES as $path) {
            $this->assertSame([[126, 0, 0], true, false, 0, 0, 0],
                $this->pmssRunTextContainerRowsFixture($this->fixture($path), 'md1', <<<'PHP'
    foreach (array_merge([null, false, true, 0, 1, -1, 1.5, INF, NAN], $containers) as $bad) {
        foreach ([$bad, ['array' => $bad, 'resync' => 'recovery = 7.5%'],
            ['array' => 'md1', 'resync' => $bad]] as $entry) {
            $rows[] = pmssStorageHealthHomeRaidActivity('/fixture/mounts', [$entry]);
            // A rejected row must not hide a later independently valid notice.
            $rows[] = pmssStorageHealthHomeRaidActivity('/fixture/mounts', [$entry,
                ['array' => 'md1', 'flags' => ['degraded']]]) === ['array' => 'md1', 'flags' => ['degraded']];
        }
        $rows[] = pmssStorageHealthHomeRaidActivity('/fixture/mounts', [
            ['array' => 'md1', 'resync' => $bad, 'flags' => ['degraded']],
        ]) === ['array' => 'md1', 'flags' => ['degraded']];
    }
PHP, [], 'conversion fault', '[count($rows), count(array_filter($rows, static function ($value) { return $value !== null && $value !== true; })), ftell($stream)]'), $path);
        }
    }

    public function testNulActivityCannotBecomeARecoveryNoticeAfterTrimming(): void
    {
        foreach (self::SOURCES as $path) {
            $this->assertSame([true, true], $this->pmssRunInlinePhpJson($this->fixture($path).\pmssTestingJsonReportSource(<<<'PHP'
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
PHP, '[count($results) > 0, !in_array(false, $results, true)]', '$results = [];')), $path);
        }
    }

    public function testValidRecordsKeepPayloadOrderFallbacksAndActivityPrecedence(): void
    {
        foreach (self::SOURCES as $path) {
            $this->assertSame(array_fill(0, 12, true),
                $this->pmssRunInlinePhpJson($this->fixture($path).<<<'PHP'
$degraded = ['array' => 'md1', 'flags' => ['degraded']];
$activity = ['array' => 'md1', 'resync' => " \trecovery = 7.5% finish=60.0min speed=2000K/sec\r\n"];
$summary = ['operation' => 'recovery', 'progress' => '7.5%', 'eta' => '60.0min', 'speed' => '2000K/sec', 'array' => 'md1'];
PHP
            .FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([[[], null], [[['array' => 'md1']], null], [[['array' => 'md1', 'resync' => null]], null],
    [[['array' => 'md0', 'resync' => 'check = 50%']], null], [[$degraded], $degraded],
    [[array_replace($degraded, ['resync' => null])], $degraded],
    [[array_replace($degraded, ['resync' => 'unrecognized'])], $degraded],
    [[$activity], $summary], [[$degraded, $activity], $summary], [[$activity, $degraded], $summary],
    [[array_replace($activity, ['flags' => ['degraded', 'rebuild_in_progress']])], $summary],
    [[$activity, ['array' => 'md1', 'resync' => 'check = 50%']], $summary]] as [$entries, $expected]) {
    $rows[] = pmssStorageHealthHomeRaidActivity('/fixture/mounts', $entries) === $expected;
}
PHP)), $path);
        }
    }

    /** Only the mount reader and canonical lookup are intercepted; parsing uses the shipped helper. */
    private function fixture(string $path): string
    {
        return $this->pmssObservationFixture('StorageHomeActivityInputFixture', $path,
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/storageHealth/common.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('etc/skel/www/storageHealthRaidDisplay.php'), true).';'.<<<'PHP'
function file($path, $flags) {
    if ($path !== '/fixture/mounts' || $flags !== FILE_IGNORE_NEW_LINES) throw new \RuntimeException('Unexpected mount read');
    return ['/dev/md1 /home ext4 rw 0 0'];
}
function realpath($path) { return false; }
function pmssCustomerFileRead($path, $allowProc) { throw new \RuntimeException('Unexpected snapshot read'); }
PHP
        );
    }
}
