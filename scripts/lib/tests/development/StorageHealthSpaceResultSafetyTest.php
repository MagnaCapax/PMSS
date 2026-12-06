<?php
/** Verify capture-result guards in scripts/lib/storageHealth/space.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';
require_once dirname(__DIR__, 2).'/storageHealth/space.php';

class StorageHealthSpaceResultSafetyTest extends TestCase
{
    private const STAT_OK = "4096 1000 200 100 1000 900\n";
    /** Keep expected payload fields and order explicit, independent of production parsing. */
    private const ROOT_ENTRY = [
        'timestamp' => 'fixture-time', 'kind' => 'fs', 'device' => '/',
        'severity' => 'ok', 'flags' => [], 'metrics' => [
            'total_bytes' => 3686400, 'free_bytes' => 409600,
            'free_percent' => 11.1, 'inode_free_percent' => 90.0,
        ],
    ];

    public function testMalformedCaptureResultsCannotCertifySpaceOrStopLaterMounts(): void
    {
        // A conversion hook must never turn a malformed boundary value into valid text.
        $object = \pmssTestingStringableValue('', new \RuntimeException('Unexpected conversion'));
        $results = [null, false, true, 0, 0.0, '', 'result', $object, [],
            ['rc' => 0], ['stdout' => self::STAT_OK]];
        foreach (\pmssTestingFieldMutations(['rc' => 0, 'stdout' => self::STAT_OK], ['rc'],
            [null, false, true, 0.0, -0.5, '0', 'success', '', [], $object]) as [, $result]) $results[] = $result;
        foreach (\pmssTestingFieldMutations(['rc' => 0, 'stdout' => self::STAT_OK], ['stdout'],
            [null, false, true, 0, 1.5, [], $object]) as [, $result]) $results[] = $result;
        // Ordinary failed or timed-out probes cannot certify even valid partial text.
        foreach (\pmssTestingFieldMutations(['rc' => 0, 'stdout' => self::STAT_OK], ['rc'],
            [1, 75, 124, 137, -1]) as [, $result]) $results[] = $result;
        foreach (\pmssTestingFieldMutations(['rc' => 0, 'stdout' => self::STAT_OK], ['stderr'],
            [false, true, 0, 1, -1, 1.5, INF, NAN, [], ['diagnostic'], $object]) as [, $result]) $results[] = $result;
        // Check every byte boundary, including NULs whitespace normalization could hide.
        foreach (\pmssTestingNulInsertions("warning\n") as $stderr) {
            $results[] = ['rc' => 0, 'stdout' => self::STAT_OK, 'stderr' => $stderr];
        }

        foreach ($results as $index => $result) {
            $calls = [];
            $capture = static function (string $command, int $timeout) use ($result, &$calls) {
                $calls[] = [$command, $timeout];
                return count($calls) === 1 ? $result : ['rc' => 0, 'stdout' => self::STAT_OK];
            };
            // Neither mount needs device-ID lookup, keeping every case independent of the host.
            $entries = \pmssStorageHealthSnapshotSpace('fixture-time', ['/fixture/mount', '/'], $capture);
            $this->assertSame([[
                'timestamp' => 'fixture-time', 'kind' => 'fs', 'device' => '/fixture/mount',
                'severity' => 'warn', 'flags' => ['space_unreadable'], 'metrics' => [],
            ], self::ROOT_ENTRY, [
                ["stat -f -c '%S %b %f %a %c %d' '/fixture/mount'", 15],
                ["stat -f -c '%S %b %f %a %c %d' '/'", 15],
            ]], [$entries[0], $entries[1], $calls], 'result '.$index);
        }
        $this->assertSame(0, $object->calls);
    }

    public function testDiagnosticContainersRemainUnconvertedAndStreamsStayOpen(): void
    {
        $observed = \pmssTestingTextContainerCapture('diagnostic', static function (array $values): array {
            $rows = [];
            foreach ($values as $stderr) {
                // Injected captures keep both stream inputs and every mount independent of the host.
                $capture = static function (string $command, int $timeout) use ($stderr): array {
                    return ['rc' => 0, 'stdout' => self::STAT_OK, 'stderr' => $stderr];
                };
                $rows[] = \pmssStorageHealthSnapshotSpace('fixture-time', ['/'], $capture);
            }
            return $rows;
        });
        $this->assertSame([array_fill(0, 9, [[
            'timestamp' => 'fixture-time', 'kind' => 'fs', 'device' => '/',
            'severity' => 'warn', 'flags' => ['space_unreadable'], 'metrics' => [],
        ]]), true, false, 0, 0, 0], $observed);
    }

    public function testSuccessfulCaptureKeepsMetricsWithoutRequiringUnusedFields(): void
    {
        $results = [['rc' => 0, 'stdout' => self::STAT_OK]];
        foreach (\pmssTestingFieldMutations(['rc' => 0, 'stdout' => self::STAT_OK], ['stderr'],
            [null, '', 'diagnostic text', " \t\r\n", "warning\nnext"]) as [, $result]) $results[] = $result;
        foreach ($results as $result) {
            $calls = [];
            $capture = static function (string $command, int $timeout) use ($result, &$calls): array {
                $calls[] = [$command, $timeout];
                return $result;
            };
            $entries = \pmssStorageHealthSnapshotSpace('fixture-time', ['/'], $capture);
            $this->assertSame([[self::ROOT_ENTRY], [["stat -f -c '%S %b %f %a %c %d' '/'", 15]]], [$entries, $calls]);
        }
    }
}
