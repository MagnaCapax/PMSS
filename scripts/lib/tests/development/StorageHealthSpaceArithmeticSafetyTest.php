<?php
/** Verify integer bounds in scripts/lib/storageHealth/space.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/storageHealth/space.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';

class StorageHealthSpaceArithmeticSafetyTest extends TestCase
{
    public function testEveryCounterRejectsUnrepresentableDecimals(): void
    {
        // Exercise each field independently, including zero-padded overflow values.
        foreach ([substr((string) PHP_INT_MAX, 0, -1).'8', PHP_INT_MAX.'0',
            '000'.PHP_INT_MAX.'0', str_repeat('9', 80)] as $overflow) {
            foreach (\pmssTestingFieldMutations(['4096', '1000', '200', '100', '1000', '900'],
                range(0, 5), [$overflow]) as [$field, $fields]) {
                $this->assertSame(null, \pmssStorageHealthSpaceParse(implode(' ', $fields)."\n"), 'field '.$field);
            }
        }
    }

    public function testArithmeticOverflowUsesUnreadableRecordAndContinuesCollection(): void
    {
        $half = intdiv(PHP_INT_MAX, 2);
        foreach ([
            [1, PHP_INT_MAX, 0, 1, 1, 1],
            [1, PHP_INT_MAX, 0, PHP_INT_MAX, 0, 0],
            [1, PHP_INT_MAX, 1, 2, 1, 1],
            [2, $half + 1, 0, 0, 0, 0],
            [4096, intdiv(PHP_INT_MAX, 4096) + 1, 0, 0, 0, 0],
            // Total bytes fit here; the independent available-byte product does not.
            [PHP_INT_MAX, 1, 2, 2, 0, 0],
        ] as $fields) {
            $output = implode(' ', $fields)."\n";
            $this->assertSame(null, \pmssStorageHealthSpaceParse($output));
            $commands = [];
            $capture = static function (string $command, int $timeout) use ($output, &$commands): array {
                $commands[] = [$command, $timeout];
                return ['rc' => 0, 'stdout' => count($commands) === 1 ? $output : "1 2 1 1 0 0\n"];
            };
            $entries = \pmssStorageHealthSnapshotSpace('fixture-time', ['/fixture/mount', '/'], $capture);
            $this->assertSame([
                'timestamp' => 'fixture-time', 'kind' => 'fs', 'device' => '/fixture/mount',
                'severity' => 'warn', 'flags' => ['space_unreadable'], 'metrics' => [],
            ], $entries[0]);
            $this->assertSame([
                'timestamp' => 'fixture-time', 'kind' => 'fs', 'device' => '/',
                'severity' => 'ok', 'flags' => [], 'metrics' => [
                    'total_bytes' => 2, 'free_bytes' => 1, 'free_percent' => 50.0, 'inode_free_percent' => null,
                ],
            ], $entries[1]);
            $this->assertSame([
                ["stat -f -c '%S %b %f %a %c %d' '/fixture/mount'", 15],
                ["stat -f -c '%S %b %f %a %c %d' '/'", 15],
            ], $commands);
        }
    }

    public function testRepresentableBoundariesRetainIntegerByteCounts(): void
    {
        $wholeBlocks = intdiv(PHP_INT_MAX, 4096);
        foreach ([
            [[1, PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX], PHP_INT_MAX, PHP_INT_MAX, 100.0, 100.0],
            [[PHP_INT_MAX, 1, 0, 0, 0, 0], PHP_INT_MAX, 0, 0.0, null],
            [[1, PHP_INT_MAX, 1, 1, 0, 0], PHP_INT_MAX, 1, 0.0, null],
            [[4096, $wholeBlocks, $wholeBlocks, $wholeBlocks, 1, 0], $wholeBlocks * 4096, $wholeBlocks * 4096, 100.0, 0.0],
            // This change guards representation, preserving existing counter relationships.
            [[1, 1, 2, 2, 1, 2], 1, 2, 200.0, 200.0],
        ] as [$fields, $total, $free, $percent, $inodePercent]) {
            foreach (['', '000'] as $padding) {
                $this->assertSame([
                    'total_bytes' => $total, 'free_bytes' => $free,
                    'free_percent' => $percent, 'inode_free_percent' => $inodePercent,
                ], \pmssStorageHealthSpaceParse($padding.implode(' '.$padding, $fields)."\n"));
            }
        }
    }

    public function testOrdinarySamplesRetainZeroesWhitespaceRoundingAndSeverity(): void
    {
        foreach ([
            ["0004096 001000 000200 000100 001000 000900\r\n", 3686400, 409600, 11.1, 90.0, 'ok'],
            ["4096 1000 200 0 1000 0\n", 3276800, 0, 0.0, 0.0, 'fail'],
            ["4096 1000 200 100 0 0\t\n", 3686400, 409600, 11.1, null, 'ok'],
            ["4096 1000 200 80 1000 900\n", 3604480, 327680, 9.1, 90.0, 'warn'],
            ["4096 1000 200 10 1000 900\n", 3317760, 40960, 1.2, 90.0, 'fail'],
            ["4096 1000 200 500 1000 20\n", 5324800, 2048000, 38.5, 2.0, 'fail'],
        ] as [$output, $total, $free, $percent, $inodePercent, $severity]) {
            $metrics = \pmssStorageHealthSpaceParse($output);
            $this->assertSame([
                'total_bytes' => $total, 'free_bytes' => $free,
                'free_percent' => $percent, 'inode_free_percent' => $inodePercent,
            ], $metrics);
            $this->assertSame($severity, \pmssStorageHealthSpaceSeverity($metrics));
        }
    }
}
