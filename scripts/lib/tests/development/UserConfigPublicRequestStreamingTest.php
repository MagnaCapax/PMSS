<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/user/userConfigCli.php';

/** Keep CLI validation strict and explicit while preserving the existing boolean grammar. */
class UserConfigPublicRequestStreamingTest extends TestCase
{
    public function testParserAcceptsExplicitBooleansAndAnAbsentOption(): void
    {
        $this->assertSame(null, \pmssUserConfigParsePublicRequestStreamingOption(null));
        foreach (['true', '1', 'yes', 'on', ' TRUE '] as $raw) {
            $this->assertSame(true, \pmssUserConfigParsePublicRequestStreamingOption($raw));
        }
        foreach (['false', '0', 'no', 'off', ' FALSE '] as $raw) {
            $this->assertSame(false, \pmssUserConfigParsePublicRequestStreamingOption($raw));
        }
    }

    public function testParserRejectsEmptyBareAndMalformedValues(): void
    {
        foreach (['', true, false, 1, 0, 1.5, [], new \stdClass(), 'stream', '2', "true\0", "false\0"] as $raw) {
            $this->assertThrows(\InvalidArgumentException::class, static function () use ($raw): void {
                \pmssUserConfigParsePublicRequestStreamingOption($raw);
            });
        }
    }

    public function testCliRejectsInvalidValuesBeforeLookingUpAnAccount(): void
    {
        foreach (['--public-request-streaming' => '--public-request-streaming requires true or false',
            '--public-request-streaming=' => '--public-request-streaming requires true or false',
            '--public-request-streaming=stream' => 'Invalid --public-request-streaming value',
            '--public-request-streaming=2' => 'Invalid --public-request-streaming value'] as $flag => $error) {
            $capture = $this->pmssRunRepoPhpScriptCommandWithTempStderr('scripts/util/userConfig.php', ['strmtst', $flag]);
            $this->pmssAssertCommandFailsToStderr($capture['result'], $capture['stderrPath'], $error."\n");
        }
    }

    public function testUsageDocumentsTheDefaultAndTargetedReload(): void
    {
        $this->assertStringContainsAllStrings(['--public-request-streaming=true|false',
            'default: false', 'saves and reloads nginx only'], \pmssUserConfigCliUsage());
    }
}
