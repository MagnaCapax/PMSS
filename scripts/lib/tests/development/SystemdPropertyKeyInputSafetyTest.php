<?php
/** Verify systemd property key boundaries without host queries or conversion hooks. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../runtime/systemdProperties.php';
require_once __DIR__.'/../../testing/inputFixture.php';

final class SystemdPropertyKeyInputSafetyTest extends TestCase
{
    public function testMalformedRequestedKeysRejectTheWholeCaptureWithoutConversion(): void
    {
        $result = \pmssTestingTextContainerCapture('TasksCurrent', function ($containers, $stream) {
            foreach ($containers as $key) {
                foreach ([[$key], [$key, 'TasksCurrent'], ['TasksCurrent', $key],
                    ['MemoryCurrent', $key, 'TasksCurrent']] as $names) {
                    foreach (['', "MemoryCurrent=12\nTasksCurrent=7", "TasksCurrent=7\0"] as $output) {
                        $this->assertSame([], \pmssParseSystemdPropertyOutput($names, $output));
                    }
                }
            }
            return is_resource($stream) && ftell($stream) === 0;
        });
        $this->assertSame([true, true, false, 0, 0, 0], $result);
    }

    public function testMalformedProjectionKeysDiscardEarlierFieldsAndIgnoreDefaults(): void
    {
        $result = \pmssTestingTextContainerCapture('tasks', function ($containers, $stream) {
            foreach ($containers as $key) {
                foreach ([['TasksCurrent' => $key], ['MemoryCurrent' => 'memory', 'TasksCurrent' => $key],
                    ['TasksCurrent' => $key, 'MemoryCurrent' => 'memory']] as $map) {
                    foreach ([[], ['TasksCurrent' => '7'], ['TasksCurrent' => null],
                        ['TasksCurrent' => ''], ['TasksCurrent' => '[not set]']] as $properties) {
                        $properties['MemoryCurrent'] = '12';
                        foreach ([[], ['TasksCurrent' => 0]] as $defaults) {
                            $this->assertSame(null, \pmssMapSystemdIntProperties($properties, $map, $defaults));
                        }
                    }
                }
            }
            return is_resource($stream) && ftell($stream) === 0;
        });
        $this->assertSame([true, true, false, 0, 0, 0], $result);
    }

    public function testRequestedScalarKeysKeepLegacyCoercionAndDuplicatePrecedence(): void
    {
        $cases = [
            [[], []], [['TasksCurrent'], ['TasksCurrent' => '7']],
            [['TasksCurrent', 'MemoryCurrent', 'TasksCurrent'], ['TasksCurrent' => '7', 'MemoryCurrent' => '12']],
            [[7, '7'], [7 => '8']], [[true], [1 => '9']],
            [[false, null, ''], ['' => '']], [[0], [0 => '10']], [[1.5], ['1.5' => '11']],
        ];
        $output = "MemoryCurrent=12\nTasksCurrent=99\nTasksCurrent=7\n7=8\n1=9\n0=10\n1.5=11";
        foreach ($cases as [$names, $expected]) {
            $this->assertSame($expected, \pmssParseSystemdPropertyOutput($names, $output));
        }
        $this->assertSame(['TasksCurrent' => '', 'MemoryCurrent' => ''],
            \pmssParseSystemdPropertyOutput(['TasksCurrent', 'MemoryCurrent'], $output."\0"));
    }

    public function testProjectionScalarKeysRetainOrderingDefaultsAndEmptyMap(): void
    {
        foreach ([['tasks', ['tasks' => 7]], ['', ['' => 7]], [null, ['' => 7]],
            [false, [0 => 7]], [true, [1 => 7]], [2, [2 => 7]], [2.0, [2 => 7]]] as [$key, $expected]) {
            $this->assertSame($expected,
                \pmssMapSystemdIntProperties(['TasksCurrent' => '007'], ['TasksCurrent' => $key]));
            $this->assertSame($expected,
                \pmssMapSystemdIntProperties([], ['TasksCurrent' => $key], ['TasksCurrent' => 7]));
        }
        $this->assertSame(['shared' => 12], \pmssMapSystemdIntProperties(
            ['TasksCurrent' => '7', 'MemoryCurrent' => '12'],
            ['TasksCurrent' => 'shared', 'MemoryCurrent' => 'shared']));
        $this->assertSame(['tasks' => 7, 'memory' => 12], \pmssMapSystemdIntProperties(
            ['MemoryCurrent' => '12', 'TasksCurrent' => '7'],
            ['TasksCurrent' => 'tasks', 'MemoryCurrent' => 'memory']));
        $this->assertSame([], \pmssMapSystemdIntProperties([], []));
    }
}
