<?php
/** Verify selected systemd integer values and defaults without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../runtime/systemdProperties.php';
require_once __DIR__.'/../../testing/inputFixture.php';

class SystemdPropertyIntegerEvidenceSafetyTest extends TestCase
{
    /** Corruption cannot select an optional default or preserve an earlier valid field. */
    public function testNulValuesRejectTheWholeProjectionBeforeDefaults(): void
    {
        $map = ['IOReadBytes' => 'bytes', 'IOReadOperations' => 'ops'];
        foreach (['0', '007', '18446744073709551615', '', '[not set]', ' 7 '] as $raw) {
            foreach (\pmssTestingNulInsertions($raw) as $value) {
                foreach ([[], ['IOReadOperations' => 0]] as $defaults) {
                    $this->assertSame(null, \pmssMapSystemdIntProperties(
                        ['IOReadBytes' => '12', 'IOReadOperations' => $value], $map, $defaults));
                }
            }
        }
    }

    /** Invalid fallback types cannot fabricate zero or one, convert objects, or consume streams. */
    public function testMalformedDefaultsRejectWithoutConversionOrConsumption(): void
    {
        $result = \pmssTestingTextContainerCapture('7', function ($containers, $stream) {
            foreach (array_merge([null, false, true, 0.0, 7.5, INF, -INF, NAN, '', '0', '7'],
                array_values($containers)) as $default) {
                foreach ([[], ['TasksCurrent' => null], ['TasksCurrent' => ''],
                    ['TasksCurrent' => '[not set]'], ['TasksCurrent' => '-1']] as $properties) {
                    $this->assertSame(null, \pmssMapSystemdIntProperties(
                        $properties, ['TasksCurrent' => 'tasks'], ['TasksCurrent' => $default]));
                    $this->assertTrue(is_resource($stream));
                    $this->assertSame(0, ftell($stream));
                }
                // Valid observations do not inspect an unused malformed fallback.
                $this->assertSame(['tasks' => 7], \pmssMapSystemdIntProperties(
                    ['TasksCurrent' => '007'], ['TasksCurrent' => 'tasks'], ['TasksCurrent' => $default]));
            }
            return true;
        });
        $this->assertSame([true, true, false, 0, 0, 0], $result);
    }

    /** Preserve integer bounds, legacy scalar handling, output ordering and overflow refusal. */
    public function testNativeDefaultsAndValidCounterPrecedenceStayUnchanged(): void
    {
        foreach ([PHP_INT_MIN, -1, 0, 7, PHP_INT_MAX] as $default) {
            foreach ([[], ['TasksCurrent' => null], ['TasksCurrent' => false],
                ['TasksCurrent' => ''], ['TasksCurrent' => '[not set]'],
                ['TasksCurrent' => '-1'], ['TasksCurrent' => ' 7 ']] as $properties) {
                $this->assertSame(['tasks' => $default], \pmssMapSystemdIntProperties(
                    $properties, ['TasksCurrent' => 'tasks'], ['TasksCurrent' => $default]));
            }
            foreach ([['000', 0], ['007', 7], [7, 7], [7.0, 7], [true, 1],
                [(string) PHP_INT_MAX, PHP_INT_MAX]] as [$raw, $expected]) {
                $this->assertSame(['bytes' => 12, 'tasks' => $expected], \pmssMapSystemdIntProperties(
                    ['IOReadBytes' => '12', 'TasksCurrent' => $raw],
                    ['IOReadBytes' => 'bytes', 'TasksCurrent' => 'tasks'], ['TasksCurrent' => $default]));
            }
            $this->assertSame(null, \pmssMapSystemdIntProperties(
                ['TasksCurrent' => PHP_INT_MAX.'0'], ['TasksCurrent' => 'tasks'], ['TasksCurrent' => $default]));
        }
        // Missing required counters and corrupt containers still cannot select a default.
        $this->assertSame(null, \pmssMapSystemdIntProperties([], ['TasksCurrent' => 'tasks']));
        $this->assertSame(null, \pmssMapSystemdIntProperties(
            ['TasksCurrent' => []], ['TasksCurrent' => 'tasks'], ['TasksCurrent' => 0]));
        $this->assertSame([], \pmssMapSystemdIntProperties([], [], ['TasksCurrent' => new \stdClass()]));
    }
}
