<?php
/** Verify capture-result guards in scripts/lib/storageHealth/space.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';
require_once dirname(__DIR__, 2).'/storageHealth/space.php';

class StorageHealthSpaceResultSafetyTest extends TestCase
{
    private const STAT_OK = "4096 1000 200 100 1000 900\n";

    public function testMalformedCaptureResultsCannotCertifySpaceOrStopLaterMounts(): void
    {
        // A conversion hook must never turn a malformed boundary value into valid text.
        $object = \pmssTestingStringableValue('', new \RuntimeException('Unexpected conversion'));
        $results = [null, false, true, 0, 0.0, '', 'result', $object, [],
            ['rc' => 0], ['stdout' => self::STAT_OK]];
        foreach ([null, false, true, 0.0, -0.5, '0', 'success', '', [], $object] as $status) {
            $results[] = ['rc' => $status, 'stdout' => self::STAT_OK];
        }
        foreach ([null, false, true, 0, 1.5, [], $object] as $output) {
            $results[] = ['rc' => 0, 'stdout' => $output];
        }
        // Ordinary failed or timed-out probes cannot certify even valid partial text.
        foreach ([1, 75, 124, 137, -1] as $status) {
            $results[] = ['rc' => $status, 'stdout' => self::STAT_OK];
        }

        foreach ($results as $index => $result) {
            $calls = [];
            $capture = static function (string $command, int $timeout) use ($result, &$calls) {
                $calls[] = [$command, $timeout];
                return count($calls) === 1 ? $result : ['rc' => 0, 'stdout' => self::STAT_OK];
            };
            // Neither mount needs device-ID lookup, keeping every case independent of the host.
            $entries = \pmssStorageHealthSnapshotSpace('fixture-time', ['/fixture/mount', '/'], $capture);
            $this->assertSame([
                'timestamp' => 'fixture-time', 'kind' => 'fs', 'device' => '/fixture/mount',
                'severity' => 'warn', 'flags' => ['space_unreadable'], 'metrics' => [],
            ], $entries[0], 'result '.$index);
            $this->assertSame($this->successfulEntry('/'), $entries[1], 'continuation '.$index);
            $this->assertSame([
                ["stat -f -c '%S %b %f %a %c %d' '/fixture/mount'", 15],
                ["stat -f -c '%S %b %f %a %c %d' '/'", 15],
            ], $calls, 'commands '.$index);
        }
    }

    public function testSuccessfulCaptureKeepsMetricsWithoutRequiringUnusedFields(): void
    {
        foreach ([['rc' => 0, 'stdout' => self::STAT_OK],
            ['rc' => 0, 'stdout' => self::STAT_OK, 'stderr' => 'diagnostic text']] as $result) {
            $calls = [];
            $capture = static function (string $command, int $timeout) use ($result, &$calls): array {
                $calls[] = [$command, $timeout];
                return $result;
            };
            $this->assertSame([$this->successfulEntry('/')],
                \pmssStorageHealthSnapshotSpace('fixture-time', ['/'], $capture));
            $this->assertSame([["stat -f -c '%S %b %f %a %c %d' '/'", 15]], $calls);
        }
    }

    /** Keep expected payload fields and order explicit, independent of production parsing. */
    private function successfulEntry(string $mount): array
    {
        return [
            'timestamp' => 'fixture-time', 'kind' => 'fs', 'device' => $mount,
            'severity' => 'ok', 'flags' => [], 'metrics' => [
                'total_bytes' => 3686400, 'free_bytes' => 409600,
                'free_percent' => 11.1, 'inode_free_percent' => 90.0,
            ],
        ];
    }
}
