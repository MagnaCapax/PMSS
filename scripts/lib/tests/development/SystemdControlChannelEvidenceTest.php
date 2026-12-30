<?php
/** Verify failing probe evidence, bounded diagnostics and the real default starvation callback. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/matcherFixture.php';
require_once dirname(__DIR__, 2).'/systemdControlChannel.php';

class SystemdControlChannelEvidenceTest extends TestCase
{
    public function testFailureEvidenceRetainsCaptureAndElapsedSecondsForEitherProbe(): void
    {
        foreach ([false, true] as $sessions) foreach ([null, new \stdClass(), ['rc' => 1], ['rc' => 124]] as $result) {
            $results = $sessions ? [['rc' => 0, 'stdout' => 'Version=252'], $result] : [$result];
            $capture = static function () use (&$results) { return array_shift($results); };
            $evidence = ['stale'];
            $started = microtime(true);
            $this->assertSame($sessions ? 'loginctl_sessions' : 'systemctl_version',
                \pmssSystemdControlChannelFailure($capture, $evidence));
            $elapsed = microtime(true) - $started;
            $this->assertSame($result, $evidence['capture']);
            $this->assertTrue(is_float($evidence['seconds']));
            $this->assertTrue($evidence['seconds'] >= 0 && $evidence['seconds'] <= $elapsed);
            $this->assertSame([], $results);
        }
        $results = [['rc' => 0, 'stdout' => 'Version=252'], ['rc' => 0]];
        $this->assertSame('', \pmssSystemdControlChannelFailure(
            static function () use (&$results) { return array_shift($results); }, $evidence));
        $this->assertSame(null, $evidence, 'healthy probes clear stale failure evidence');
    }

    public function testFailureLogKeepsOnlyAShortNativeStderrLine(): void
    {
        $text = \pmssTestingStringableValue('bad', new \Error('unexpected conversion'));
        foreach ([[null, ''], [[], ''], [$text, ''], ["first\nsecond", 'first'],
            ["first\rsecond", 'first'], ["first\tline\0\x1b\rsecond", 'first line '],
            [str_repeat('x', 250), str_repeat('x', 200)]] as [$stderr, $expected]) {
            $logs = [];
            $this->assertSame(1, \pmssSystemdControlChannelCheck(
                static function () use ($stderr): array { return ['rc' => 137, 'stderr' => $stderr]; },
                static function (): int { throw new \RuntimeException('unexpected recovery'); },
                $this->pmssMakeArrayLogger($logs), null,
                static function (): string { return 'host CPU starved'; }));
            $this->assertSame(1, count($logs));
            $this->assertMatches('/^control channel failed: systemctl_version; rc=137 seconds=\d+\.\d{3} stderr='
                .preg_quote($expected, '/').'; repair deferred: host CPU starved$/', $logs[0]);
        }
    }

    public function testDefaultCallbackMeasuresCpuStarvationWithTheRealHelper(): void
    {
        // Inspect the public callable default, then run it against a private proc fixture, never this host.
        $function = new \ReflectionFunction('pmssSystemdControlChannelCheck');
        $callback = $function->getParameters()[4]->getDefaultValue();
        $this->assertTrue(is_callable($callback));
        $root = $this->pmssMakeTempDir('control-load-');
        $this->pmssWriteFile($root.'/pressure/cpu', "some avg10=1.00 avg60=78.00 avg300=1.00 total=1\n");
        $this->assertSame('host CPU starved (cpu pressure some avg60 78.0% >= 40%)', $callback($root,
            static function (): void { throw new \RuntimeException('pressure needs no steal sample'); }, $root.'/iostat'));
    }
}
