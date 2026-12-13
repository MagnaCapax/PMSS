<?php
/** Guard direct storage-health metric chunks without conversions, device access or process launch. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';
require_once dirname(__DIR__, 2).'/storageHealth/deviceParse.php';

class StorageHealthMetricChunkSafetyTest extends TestCase
{
    public function testMalformedChunksRetainMetricsWithoutWarningsOrConversionHooks(): void
    {
        $patterns = ['/counter\s*:\s*(\d+)/' => ['counter', 'copy']];
        $metrics = ['counter' => 3, 'copy' => 3, 'retained' => 'fixture'];
        set_error_handler(static function ($severity, $message, $file, $line): void {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            $capture = \pmssTestingTextContainerCapture('counter : 7', function ($containers, $stream) use ($patterns, $metrics) {
                $position = ftell($stream);
                foreach (array_merge([null, false, true, 0, 7, -1, 1.5, INF, -INF, NAN], $containers) as $chunk) {
                    $this->assertSame($metrics, \pmssStorageHealthMetricsParse([$chunk], $patterns, $metrics));
                    // Invalid chunks must not prevent a later intact observation from being collected.
                    $this->assertSame(['counter' => 9, 'copy' => 9, 'retained' => 'fixture'],
                        \pmssStorageHealthMetricsParse(['counter : 5', $chunk, 'counter : 9'], $patterns, $metrics));
                }
                return ftell($stream) === $position;
            });
        } finally {
            restore_error_handler();
        }
        // The helper borrows inputs: no stream consumption, closure or object conversion.
        $this->assertSame([true, true, false, 0, 0, 0], $capture);
    }

    public function testNulCorruptionCannotSupplyPartialCountersOrOverwriteIntactChunks(): void
    {
        $patterns = ['/counter\s*:\s*(\d+)/' => ['counter']];
        foreach (\pmssTestingNulInsertions('counter : 7') as $chunk) {
            foreach ([$chunk, 'counter : 8'.$chunk.'counter : 9'] as $raw) {
                $this->assertSame(['counter' => null],
                    \pmssStorageHealthMetricsParse([$raw], $patterns, ['counter' => null]));
                $this->assertSame(['counter' => 2],
                    \pmssStorageHealthMetricsParse(['counter : 2', $raw], $patterns, ['counter' => null]));
                $this->assertSame(['counter' => 4],
                    \pmssStorageHealthMetricsParse([$raw, 'counter : 4'], $patterns, ['counter' => null]));
            }
        }
    }

    public function testCleanChunksKeepOrderingFirstMatchAliasesAndOverflowPolicy(): void
    {
        $patterns = ['/counter\s*:\s*(\d+)/' => ['counter', 'copy']];
        $metrics = ['counter' => null, 'copy' => null, 'retained' => 'fixture'];
        foreach ([
            [[], null],
            [['', " \t\r\n", 'unrecognized text'], null],
            [['counter : 0'], 0],
            [['counter : 007'], 7],
            [["counter : 2\r\ncounter : 9\r\n"], 2],
            [['counter : 2', 'counter : 9'], 9],
            [['counter : '.PHP_INT_MAX], PHP_INT_MAX],
            [['counter : '.PHP_INT_MAX.'0'], null],
            [['counter : 2', 'counter : '.PHP_INT_MAX.'0'], null],
            [['counter : '.PHP_INT_MAX.'0', 'counter : 4'], 4],
        ] as [$chunks, $value]) {
            $this->assertSame(['counter' => $value, 'copy' => $value, 'retained' => 'fixture'],
                \pmssStorageHealthMetricsParse($chunks, $patterns, $metrics));
        }
    }
}
