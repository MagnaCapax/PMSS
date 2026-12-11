<?php
/** Verify scripts/lib/systemStatus/probes.php path selectors and presence evidence without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../systemStatus.php';
require_once __DIR__.'/../../testing/inputFixture.php';

final class SystemStatusPathEvidenceSafetyTest extends TestCase
{
    public function testMalformedSelectorsNeverConvertOrReachTheProbe(): void
    {
        $this->pmssAssertNoPhpWarnings(function (): void {
            $this->assertSame([[true, 0], true, false, 0, 0, 0],
                \pmssTestingTextContainerCapture('/fixture/config', function ($containers, $stream): array {
                    foreach (array_merge([null, false, true, 0, 1, 1.5, INF, NAN, ''], $containers,
                        iterator_to_array(\pmssTestingNulInsertions('/fixture/config'))) as $path) {
                        $this->assertSame([$this->expected('', false), []], $this->observe($path, true));
                    }
                    return [is_resource($stream), ftell($stream)];
                }));
        });
    }

    public function testOnlyNativeTrueEvidenceCertifiesPresence(): void
    {
        $this->assertSame([[true, 0], true, false, 0, 0, 0],
            \pmssTestingTextContainerCapture('1', function ($containers, $stream): array {
                foreach (array_merge([null, false, true, 0, 1, -1, 0.0, 1.0, INF, NAN, '', '0', '1'], $containers) as $value) {
                    $this->assertSame([$this->expected('/fixture/config', $value === true), ['/fixture/config']],
                        $this->observe('/fixture/config', $value));
                }
                return [is_resource($stream), ftell($stream)];
            }));
    }

    public function testValidSelectorsRetainBytesAndBothViews(): void
    {
        foreach (['/fixture/config', '/fixture tools/config', "/fixture/quote'config", 'relative/config', '0', ' /fixture/config '] as $path) {
            foreach ([true, false] as $present) {
                $this->assertSame([$this->expected($path, $present), [$path]], $this->observe($path, $present));
                $expected = $this->expected($path, $present);
                $expected['system'] = [];
                $this->assertSame([$expected, [$path]], $this->observe($path, $present, false));
            }
        }
    }

    public function testComponentOnlyFilteringSkipsUnselectedPaths(): void
    {
        $probe = static function (): bool { throw new \RuntimeException('unexpected probe'); };
        $this->assertSame(['system' => [], 'component' => []], \pmssStatusProbeViews([
            'paths' => [null, ['path' => '/fixture/config', 'systemLabel' => 'Config']],
        ], $probe, $probe, $probe, false));
    }

    public function testProbeFaultsRetainIdentityAndOneObservation(): void
    {
        foreach ([\RuntimeException::class, \Error::class] as $kind) {
            $fault = new $kind('probe failure');
            $calls = [];
            $probe = static function ($path) use (&$calls, $fault): bool { $calls[] = $path; throw $fault; };
            $this->assertSame([null, $fault], \pmssTestingOperationCapture('pmssStatusProbeViews', [
                ['paths' => [['path' => '/fixture/config']]], $probe, $probe, $probe, true,
            ]));
            $this->assertSame(['/fixture/config'], $calls);
        }
    }

    /** Replace all host callbacks; only the selected pathname may be observed. */
    private function observe($path, $evidence, bool $includeSystem = true): array
    {
        $events = [];
        $probe = static function ($path) use (&$events, $evidence) { $events[] = $path; return $evidence; };
        $unexpected = static function (): void { throw new \RuntimeException('unexpected binary probe'); };
        $views = \pmssStatusProbeViews(['paths' => [
            ['systemLabel' => 'Config', 'componentName' => 'config.fixture', 'path' => $path],
        ]], $unexpected, $unexpected, $probe, $includeSystem);
        return [$views, $events];
    }

    /** Lock complete rows, including the existing missing-selector fallback. */
    private function expected(string $path, bool $present): array
    {
        return [
            'system' => [['name' => 'Config', 'status' => $present ? 'OK' : 'WARN', 'detail' => $present ? $path : $path.' missing']],
            'component' => [['name' => 'config.fixture', 'status' => $present ? 'OK' : 'WARN', 'detail' => $present ? $path : 'missing']],
        ];
    }
}
