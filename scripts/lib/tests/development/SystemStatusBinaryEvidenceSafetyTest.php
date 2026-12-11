<?php
/** Verify scripts/lib/systemStatus/probes.php binary evidence without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../systemStatus.php';
require_once __DIR__.'/../../testing/inputFixture.php';

final class SystemStatusBinaryEvidenceSafetyTest extends TestCase
{
    public function testCorruptNamesStopBeforeLookup(): void
    {
        foreach (array_merge(['', '../php', 'php;id', "php\nother"],
            iterator_to_array(\pmssTestingNulInsertions('php'))) as $binary) {
            $this->assertSame(['', []], $this->resolveObserve('/fixture/bin/php', true, $binary));
        }
    }

    public function testNonTextCapturesNeverConvertOrReachExecutableProbes(): void
    {
        $capture = \pmssTestingTextContainerCapture('/fixture/bin/php', function ($containers, $stream): array {
            foreach (array_merge([null, false, true, 0, 1, 0.0, 1.0, INF, NAN], $containers) as $value) {
                $this->assertSame(['', [self::LOOKUP]], $this->resolveObserve($value, true));
            }
            return [is_resource($stream), ftell($stream)];
        });
        $this->assertSame([[true, 0], true, false, 0, 0, 0], $capture);
    }

    public function testCorruptAndUnusableCaptureTextNeverReachesExecutableProbes(): void
    {
        foreach (array_merge(['', " \t\n", 'relative/php', "/fixture/php\nwarning", "/fixture/php\rbad"],
            iterator_to_array(\pmssTestingNulInsertions('/fixture/bin/php'))) as $resolved) {
            foreach ([true, false] as $probe) {
                $this->assertSame(['', [self::LOOKUP]], $this->resolveObserve($resolved, true, ' php ', $probe));
            }
        }
    }

    public function testOnlyNativeTrueExecutableEvidenceCertifiesPresence(): void
    {
        $capture = \pmssTestingTextContainerCapture('1', function ($containers, $stream): array {
            foreach (array_merge([null, false, true, 0, 1, -1, 0.0, 1.0, INF, NAN, '', '0', '1'], $containers) as $value) {
                $this->assertSame([$value === true ? '/fixture/bin/php' : '',
                    [self::LOOKUP, ['executable', '/fixture/bin/php']]],
                    $this->resolveObserve('/fixture/bin/php', $value));
            }
            return [is_resource($stream), ftell($stream)];
        });
        $this->assertSame([[true, 0], true, false, 0, 0, 0], $capture);
    }

    public function testValidPathsKeepTrimmingOrderAndOptionalProbePolicy(): void
    {
        foreach (['/fixture/bin/php', '/fixture tools/bin/helper', "/fixture/quote'helper"] as $path) {
            foreach ([$path, " \t".$path."\r\n"] as $resolved) {
                $this->assertSame([$path, [self::LOOKUP, ['executable', $path]]], $this->resolveObserve($resolved, true));
                $this->assertSame(['', [self::LOOKUP, ['executable', $path]]], $this->resolveObserve($resolved, false));
                $this->assertSame([$path, [self::LOOKUP]], $this->resolveObserve($resolved, false, ' php ', false));
            }
        }
    }

    public function testCallbackFaultsRetainIdentityAndProbeOrder(): void
    {
        foreach ([\RuntimeException::class, \Error::class] as $kind) {
            foreach (['lookup', 'executable'] as $phase) {
                $fault = new $kind('probe failure');
                $events = [];
                $run = static function ($command) use (&$events, $phase, $fault): string {
                    $events[] = 'lookup';
                    if ($phase === 'lookup') throw $fault;
                    return '/fixture/bin/php';
                };
                $probe = static function ($path) use (&$events, $fault): bool {
                    $events[] = 'executable';
                    throw $fault;
                };
                $this->assertSame([null, $fault], \pmssTestingOperationCapture('pmssStatusBinaryPathResolve', ['php', $run, $probe]));
                $this->assertSame($phase === 'lookup' ? ['lookup'] : ['lookup', 'executable'], $events);
            }
        }
    }

    private const LOOKUP = ['lookup', "command -v 'php'"];

    /** Retain the real resolver while replacing both external observations with traced callbacks. */
    private function resolveObserve($resolved, $evidence, string $binary = ' php ', bool $probe = true): array
    {
        $events = [];
        $run = static function ($command) use (&$events, $resolved) {
            $events[] = ['lookup', $command];
            return $resolved;
        };
        $isExecutable = static function ($path) use (&$events, $evidence) {
            $events[] = ['executable', $path];
            return $evidence;
        };
        $result = \pmssStatusBinaryPathResolve($binary, $run, $probe ? $isExecutable : null);
        return [$result, $events];
    }
}
