<?php
/** Guard performance-notice inputs in scripts/lib/storageHealth/raidParse.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';
require_once dirname(__DIR__, 2).'/storageHealth.php';

class StorageHealthPerformanceStatusTest extends TestCase
{
    public function testPerformanceStatusVariants(): void
    {
        foreach ([
            [[['array' => 'md0', 'severity' => 'warn', 'flags' => ['rebuild_in_progress']]], ['status' => 'performance_limited', 'reason' => 'RAID md0 resync in progress', 'array' => 'md0']],
            [[['array' => 'md1', 'severity' => 'fail', 'flags' => ['degraded']]], ['status' => 'performance_limited', 'reason' => 'RAID md1 degraded', 'array' => 'md1']],
            [[['array' => 'md2', 'severity' => 'warn', 'flags' => ['rebuild_in_progress'], 'operation' => 'check']], ['status' => 'performance_limited', 'reason' => 'RAID md2 check in progress', 'array' => 'md2']],
            [[['array' => 'md2', 'severity' => 'ok', 'flags' => []]], null],
        ] as [$raid, $expected]) {
            $this->assertSame($expected, \pmssStorageHealthPerformanceStatus($raid));
        }
    }

    public function testMalformedRecordsCannotConvertValuesOrHideLaterFindings(): void
    {
        $valid = ['array' => 'md7', 'severity' => 'warn', 'flags' => ['rebuild_in_progress'], 'operation' => 'recovery'];
        $expected = ['status' => 'performance_limited', 'reason' => 'RAID md7 recovery in progress', 'array' => 'md7'];
        set_error_handler(static function ($severity, $message, $file, $line): void {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            $capture = \pmssTestingTextContainerCapture('rebuild_in_progress', function ($containers, $stream) use ($valid, $expected) {
                $position = ftell($stream);
                $rows = array_merge([null, false, true, 0, 7, -1, 1.5, '', 'record'], array_values($containers));
                foreach ($containers as $value) {
                    foreach (['severity', 'array', 'operation'] as $field) {
                        $rows[] = array_replace($valid, [$field => $value]);
                    }
                    // A flag container is invalid even beside otherwise plausible findings.
                    $rows[] = array_replace($valid, ['flags' => ['no_write_intent_bitmap', $value]]);
                    if (!is_array($value)) $rows[] = array_replace($valid, ['flags' => $value]);
                }
                foreach ($rows as $entry) {
                    $this->assertSame(null, \pmssStorageHealthPerformanceStatus([$entry]));
                    $this->assertSame($expected, \pmssStorageHealthPerformanceStatus([$entry, $valid]));
                    $this->assertSame($expected, \pmssStorageHealthPerformanceStatus([$valid, $entry]));
                }
                return ftell($stream) === $position;
            });
        } finally {
            restore_error_handler();
        }
        $this->assertSame([true, true, false, 0, 0, 0], $capture);
    }

    public function testNulMetadataCannotSelectANoticeOrHideLaterFindings(): void
    {
        $valid = ['array' => 'md7', 'severity' => 'warn', 'flags' => ['rebuild_in_progress'], 'operation' => 'recovery'];
        $expected = ['status' => 'performance_limited', 'reason' => 'RAID md7 recovery in progress', 'array' => 'md7'];
        foreach (['severity', 'array', 'operation'] as $field) {
            // Cover every byte position, including leading and trailing corruption after JSON decoding.
            foreach (\pmssTestingNulInsertions($valid[$field]) as $value) {
                $bad = json_decode(json_encode(array_replace($valid, [$field => $value])), true);
                $this->assertSame(null, \pmssStorageHealthPerformanceStatus([$bad]));
                $this->assertSame($expected, \pmssStorageHealthPerformanceStatus([$bad, $valid]));
                $this->assertSame($expected, \pmssStorageHealthPerformanceStatus([$valid, $bad]));
            }
        }
    }

    public function testNulFlagsCannotCertifyAWarningEvenBesideRecognizedFindings(): void
    {
        $valid = ['array' => 'md8', 'flags' => ['degraded']];
        $expected = ['status' => 'performance_limited', 'reason' => 'RAID md8 degraded', 'array' => 'md8'];
        foreach (['rebuild_in_progress', 'degraded', 'no_write_intent_bitmap', ''] as $text) {
            foreach (\pmssTestingNulInsertions($text) as $value) {
                // Scalar flags keep their legacy array wrapping, with the same corruption guard.
                foreach ([$value, [$value], ['rebuild_in_progress', $value], [$value, 'degraded']] as $flags) {
                    $bad = ['array' => 'md9', 'severity' => 'warn', 'flags' => $flags];
                    $this->assertSame(null, \pmssStorageHealthPerformanceStatus([$bad]));
                    $this->assertSame($expected, \pmssStorageHealthPerformanceStatus([$bad, $valid]));
                    $this->assertSame($expected, \pmssStorageHealthPerformanceStatus([$valid, $bad]));
                }
            }
        }
    }

    public function testNulFreeTextAndOpaqueExtensionsKeepExactNoticeBytes(): void
    {
        foreach (['md7', " md7\t", "md7\n", 'väylä'] as $array) {
            foreach (['', 'resync', " recovery\t", "check\x01"] as $operation) {
                $entry = ['array' => $array, 'operation' => $operation, 'severity' => 'warn',
                    'flags' => ['rebuild_in_progress'], 'extension' => "opaque\0value"];
                // This boundary rejects corruption without normalizing accepted text or extension data.
                $this->assertSame(['status' => 'performance_limited',
                    'reason' => 'RAID '.$array.' '.$operation.' in progress', 'array' => $array],
                    \pmssStorageHealthPerformanceStatus([$entry]));
            }
        }
    }

    public function testScalarDefaultsAndBitmapOnlyWarningsKeepExistingSelection(): void
    {
        $default = ['status' => 'performance_limited', 'reason' => 'RAID md degraded', 'array' => 'md'];
        $bitmap = ['severity' => 'warn', 'flags' => ['no_write_intent_bitmap', 'write_intent_bitmap_unknown']];
        foreach ([
            [[], null], [['severity' => null, 'array' => null, 'operation' => null, 'flags' => null], null],
            [$bitmap, null], [array_replace($bitmap, ['flags' => ['no_write_intent_bitmap', 'no_write_intent_bitmap']]), null],
            [['flags' => 'rebuild_in_progress'], ['status' => 'performance_limited', 'reason' => 'RAID md resync in progress', 'array' => 'md']],
            [['flags' => 'degraded'], $default], [['severity' => 'warn', 'flags' => []], $default],
            [['severity' => 'fail', 'flags' => null], $default],
            [['severity' => false], $default], [['severity' => 0], $default],
            [['severity' => 1.5, 'array' => false], ['status' => 'performance_limited', 'reason' => 'RAID  degraded', 'array' => '']],
            [['severity' => 'warn', 'array' => 7, 'flags' => [null, false, true, 0, 1.5, 'degraded']],
                ['status' => 'performance_limited', 'reason' => 'RAID 7 degraded', 'array' => '7']],
            [['flags' => ['rebuild_in_progress', 'rebuild_in_progress'], 'operation' => null],
                ['status' => 'performance_limited', 'reason' => 'RAID md resync in progress', 'array' => 'md']],
            [['flags' => ['rebuild_in_progress'], 'operation' => 0],
                ['status' => 'performance_limited', 'reason' => 'RAID md 0 in progress', 'array' => 'md']],
        ] as [$entry, $expected]) {
            $this->assertSame($expected, \pmssStorageHealthPerformanceStatus([$entry]));
            $this->assertSame($expected, \pmssStorageHealthPerformanceStatus([$bitmap, $entry]));
        }
        $degraded = ['array' => 'md8', 'flags' => ['degraded']];
        $this->assertSame(['status' => 'performance_limited', 'reason' => 'RAID md8 degraded', 'array' => 'md8'],
            \pmssStorageHealthPerformanceStatus([$bitmap, $degraded, ['flags' => ['rebuild_in_progress']]]));
    }
}
