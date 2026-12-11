<?php
/** Verify scripts/lib/systemStatus/probes.php version evidence with callbacks and isolated capture fixtures. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../systemStatus.php';
require_once __DIR__.'/../../testing/inputFixture.php';

final class SystemStatusVersionEvidenceSafetyTest extends TestCase
{
    public function testMalformedCapturesNeverConvertOrConsumeStreams(): void
    {
        $this->pmssAssertNoPhpWarnings(function (): void {
            $this->assertSame([[true, 0], true, false, 0, 0, 0],
                \pmssTestingTextContainerCapture('tool 1.0', function ($containers, $stream): array {
                    foreach (array_merge([null, false, true, 0, 1, -1, 0.0, 1.0, INF, NAN], $containers) as $capture) {
                        $this->assertSame([$this->expected('present'), self::EVENTS], $this->observe($capture));
                    }
                    return [is_resource($stream), ftell($stream)];
                }));
        });
    }

    public function testNulAnywhereRetainsThePresenceFallback(): void
    {
        foreach (\pmssTestingNulInsertions(" \ttool 1.0\r\n") as $capture) {
            $this->assertSame([$this->expected('present'), self::EVENTS], $this->observe($capture));
        }
    }

    public function testTextKeepsTrimmingAndComponentPathBytes(): void
    {
        foreach (['tool 1.0', " \ttool 1.0\r\n", '0', '', " \t\r\n", "tool 1.0\nsecond line"] as $capture) {
            $detail = trim($capture);
            $this->assertSame([$this->expected($detail === '' ? 'present' : $detail), self::EVENTS], $this->observe($capture));
        }
    }

    public function testAbsentVersionCommandsNeverExecute(): void
    {
        foreach ([null, false, 0, [], '', " \t\r\n"] as $command) {
            $this->assertSame([$this->expected('present'), array_slice(self::EVENTS, 0, 2)], $this->observe('ignored', true, $command));
        }
    }

    public function testComponentOnlyReportsSkipVersionCaptures(): void
    {
        $expected = $this->expected('ignored');
        $expected['system'] = [];
        $this->assertSame([$expected, array_slice(self::EVENTS, 0, 2)], $this->observe(new \stdClass(), false));
    }

    public function testNativeRunnerRejectsNulBeforeTrimming(): void
    {
        $dir = $this->pmssMakeTempDir('status-version-capture-');
        $this->pmssTrackEnvOverrides(['PMSS_OS_RELEASE_PATH' => $this->pmssWriteFile($dir.'/os-release',
            "ID=debian\nVERSION_ID=12\nVERSION_CODENAME=bookworm\n")]);
        \pmssResetOsReleaseCache();
        try {
            $run = \pmssStatusContextResolve()['runCommand'];
            // Only shell-built-in printf payloads run; no installed version binary is probed.
            foreach ([[' tool 1.0\\n', 'tool 1.0'], ['\\000tool 1.0', ''], ['tool 1.0\\000', ''],
                ['tool\\000 1.0', ''], ['0', '0'], ['', '']] as [$payload, $expected]) {
                $this->assertSame($expected, $run('printf '.escapeshellarg($payload)));
            }
        } finally {
            \pmssResetOsReleaseCache();
        }
    }

    public function testVersionFaultsRetainIdentityAfterPresenceWasProven(): void
    {
        foreach ([\RuntimeException::class, \Error::class] as $kind) {
            $fault = new $kind('version failure');
            $calls = [];
            $run = static function ($command) use (&$calls, $fault): string {
                $calls[] = $command;
                if ($command === 'tool --version') throw $fault;
                return '/fixture/bin/tool';
            };
            $probe = static function ($path) use (&$calls): bool { $calls[] = $path; return true; };
            $this->assertSame([null, $fault], \pmssTestingOperationCapture('pmssStatusProbeViews', [
                ['binaries' => ['tool' => ['infoCommand' => 'tool --version']]], $run, $probe, $probe, true,
            ]));
            $this->assertSame(self::EVENTS, $calls);
        }
    }

    private const EVENTS = ["command -v 'tool'", '/fixture/bin/tool', 'tool --version'];

    /** Intercept lookup, executable evidence and version capture in their original order. */
    private function observe($capture, bool $includeSystem = true, $infoCommand = 'tool --version'): array
    {
        $events = [];
        $run = static function ($command) use (&$events, $capture) {
            $events[] = $command;
            return $command === "command -v 'tool'" ? '/fixture/bin/tool' : $capture;
        };
        $probe = static function ($path) use (&$events): bool { $events[] = $path; return true; };
        $views = \pmssStatusProbeViews(['binaries' => [
            'tool' => ['componentName' => 'bin.tool', 'infoCommand' => $infoCommand],
        ]], $run, $probe, $probe, $includeSystem);
        return [$views, $events];
    }

    /** The optional version line never changes an independently proven executable path. */
    private function expected(string $detail): array
    {
        return [
            'system' => [['name' => 'Binary: tool', 'status' => 'OK', 'detail' => $detail]],
            'component' => [['name' => 'bin.tool', 'status' => 'OK', 'detail' => '/fixture/bin/tool']],
        ];
    }
}
