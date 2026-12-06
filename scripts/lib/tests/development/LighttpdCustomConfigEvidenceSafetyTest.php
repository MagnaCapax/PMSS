<?php
/** Guard scripts/lib/lighttpd/watchdogCustomConfig.php evidence without service or filesystem probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/lighttpd/watchdogCustomConfig.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';

class LighttpdCustomConfigEvidenceSafetyTest extends TestCase
{
    private const HOME = '/home/fixtur01';
    private const PATH = self::HOME.'/.lighttpd/custom.d/fixture.conf';

    /** A normal failed account-UID syntax check, independent of any daemon. */
    private function capture(): array
    {
        return ['rc' => 1, 'timed_out' => false, 'stdout' => '',
            'stderr' => 'source: '.self::PATH.' line: 19 pos: 19 parser failed near here: ='];
    }

    public function testMalformedStatusesAndTimeoutsCannotSelectAFragment(): void
    {
        foreach (\pmssTestingFieldMutations($this->capture(), ['rc'],
            [null, false, true, '0', '1', '1suffix', '', 0, 0.0, 1.0, 1.5, INF, NAN, [], [1], new \stdClass()]) as [, $capture]) {
            $this->assertSame(null, \pmssLighttpdWatchdogCustomConfigFailure(self::HOME, $capture));
        }
        foreach (\pmssTestingFieldMutations($this->capture(), ['timed_out'],
            [null, true, 0, 1, '', '0', 'false', 0.0, [], new \stdClass()]) as [, $capture]) {
            $this->assertSame(null, \pmssLighttpdWatchdogCustomConfigFailure(self::HOME, $capture));
        }
        // Partial records cannot certify a completed parser invocation.
        foreach (array_keys($this->capture()) as $key) {
            $capture = $this->capture();
            unset($capture[$key]);
            $this->assertSame(null, \pmssLighttpdWatchdogCustomConfigFailure(self::HOME, $capture));
        }
    }

    public function testMalformedStreamsCannotConvertValuesOrConsumeResources(): void
    {
        $stream = fopen('php://memory', 'w+');
        $context = stream_context_create();
        $text = new class {
            public function __toString() { throw new \RuntimeException('Unexpected diagnostic conversion'); }
        };
        try {
            fwrite($stream, $this->capture()['stderr']);
            rewind($stream);
            foreach ([null, false, true, 0, 1.5, [], [self::PATH], new \stdClass(),
                $text, $stream, $context] as $value) {
                // Keep a valid attribution in the other stream; malformed evidence still refuses it.
                foreach (\pmssTestingFieldMutations(array_replace($this->capture(), ['stdout' => $this->capture()['stderr']]),
                    ['stdout', 'stderr'], [$value]) as [, $capture]) {
                    $this->assertSame(null, \pmssLighttpdWatchdogCustomConfigFailure(self::HOME, $capture));
                }
            }
            $this->assertSame(0, ftell($stream));
        } finally {
            fclose($stream);
        }
    }

    public function testCorruptBytesAnywhereInEitherStreamCannotSupplyAttribution(): void
    {
        $line = $this->capture()['stderr'];
        foreach (["\0".$line, $line."\0", $line."\nignored\0", "ignored\0\n".$line,
            "source: \0".self::PATH.' line: 19 pos: 19 parser failed', "\0"] as $output) {
            foreach (\pmssTestingFieldMutations(array_replace($this->capture(), ['stdout' => $line]),
                ['stdout', 'stderr'], [$output]) as [, $capture]) {
                $this->assertSame(null, \pmssLighttpdWatchdogCustomConfigFailure(self::HOME, $capture));
            }
        }
        foreach (['', "\0".self::HOME, self::HOME."\0", "/home/fixt\0ur01", "\0"] as $home) {
            $this->assertSame(null, \pmssLighttpdWatchdogCustomConfigFailure($home, $this->capture()));
        }
    }

    public function testNativeFailuresKeepStreamSelectionDuplicatesAndAmbiguityPolicy(): void
    {
        $line = $this->capture()['stderr'];
        foreach ([1, 2, 255, -1] as $status) {
            foreach ([[$line, ''], ['', $line], [$line, $line], [$line."\n".$line, ''],
                ["unrelated diagnostic\n".$line, ''], ['', $line."\r\n"]] as [$stderr, $stdout]) {
                $this->assertSame(self::PATH, \pmssLighttpdWatchdogCustomConfigFailure(self::HOME,
                    ['rc' => $status, 'timed_out' => false, 'stderr' => $stderr, 'stdout' => $stdout]));
            }
        }
        // Valid text without one unique eligible fragment remains unattributed.
        foreach (\pmssTestingFieldMutations($this->capture(), ['stderr'],
            ['', 'Permission denied', str_replace(self::PATH, self::HOME.'/.lighttpd.conf', $line),
                $line."\n".str_replace('fixture.conf', 'other.conf', $line)]) as [, $capture]) {
            $this->assertSame(null, \pmssLighttpdWatchdogCustomConfigFailure(self::HOME, $capture));
        }
    }
}
