<?php
/** Guard sample validation in scripts/lib/runtime/ioping.php without running host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';
require_once dirname(__DIR__, 2).'/runtime/values.php';
require_once dirname(__DIR__, 2).'/runtime/ioping.php';

class IopingMedianInputSafetyTest extends TestCase
{
    public function testMalformedScalarsRejectTheWholeSetIncludingUnselectedSamples(): void
    {
        foreach ([null, false, true, '', ' ', 'bad', '2ms', '1..2', "2\0", "\0".'2',
            INF, -INF, NAN, 'INF', 'NAN', '1e400', '-1e400', str_repeat('9', 400)] as $value) {
            // Odd/even sets and outliers must not hide a malformed value outside the median position.
            foreach ([[$value], [$value, 1, 2], [1, 2, 3, $value], [1, 2, $value, 3, 4]] as $samples) {
                $this->assertSame(null, \pmssIopingMedianMsFromSamples($samples));
            }
        }
    }

    public function testContainersNeverWarnConvertOrConsumeStreams(): void
    {
        $values = \pmssTestingTextContainerValues('2', $stream, 'unexpected conversion');
        $values['context'] = stream_context_create();
        $values['nested'] = [[2]];
        fwrite($stream, '2');
        rewind($stream);
        // Sorting objects numerically can warn before the final float conversion.
        set_error_handler(static function ($severity, $message, $file, $line): void {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            foreach ($values as $value) {
                foreach ([[$value], [$value, 1, 2], [1, 2, 3, $value]] as $samples) {
                    $this->assertSame(null, \pmssIopingMedianMsFromSamples($samples));
                }
            }
            foreach (['stringable', 'exception', 'error'] as $key) $this->assertSame(0, $values[$key]->calls);
            $this->assertSame(0, ftell($stream));
            $this->assertTrue(is_resource($stream));
        } finally {
            restore_error_handler();
            fclose($stream);
        }
    }

    public function testFiniteSamplesRetainNumericOrderingTypesAndCallerKeys(): void
    {
        foreach ([
            [[], null], [[4], 4.0], [['4'], 4.0], [[0, '0', 0.0], 0.0],
            [[3, '1'], 2.0], [['10', 2, '3'], 3.0], [['4', 1, 3.0, '2'], 2.5],
            [['1e2', '2e1', '3e1'], 30.0], [['.5', '1.5'], 1.0],
            [[-4, '-2', -3.0], -3.0], [[-1.0, 1.0], 0.0],
            [['late' => '4', 9 => 1, 'middle' => 3.0, -2 => '2'], 2.5],
            [[0.1, 0.2], 0.15000000000000002],
        ] as [$samples, $expected]) {
            $before = $samples;
            $this->assertSame($expected, \pmssIopingMedianMsFromSamples($samples));
            $this->assertSame($before, $samples);
        }
    }

    public function testFiniteExtremesKeepOverflowSafeAveraging(): void
    {
        // Validation must not impose an integer cap or discard representable float extremes.
        foreach ([
            [[1.0e308, 1.0e308], 1.0e308], [[-1.0e308, -1.0e308], -1.0e308],
            [[-1.0e308, 1.0e308], 0.0], [['1e308', '1e308'], 1.0e308],
            [[PHP_FLOAT_MAX], PHP_FLOAT_MAX], [[PHP_FLOAT_MAX, PHP_FLOAT_MAX], PHP_FLOAT_MAX],
            [[-PHP_FLOAT_MAX, -PHP_FLOAT_MAX], -PHP_FLOAT_MAX],
        ] as [$samples, $expected]) {
            $this->assertSame($expected, \pmssIopingMedianMsFromSamples($samples));
        }
    }
}
