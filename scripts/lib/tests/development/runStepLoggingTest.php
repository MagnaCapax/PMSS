<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/runtime/commands.php';
require_once dirname(__DIR__, 2).'/update/runtime/profile.php';

if (!function_exists('logmsg')) {
    function logmsg(string $message): void
    {
        RunStepLoggingTest::$logMessages[] = $message;
    }
}

class RunStepLoggingTest extends TestCase
{
    public static array $logMessages = [];

    public function testDryRunSkipsCommand(): void
    {
        self::$logMessages = [];
        $this->pmssResetRuntimeProfile();
        // The command would leave a file behind if it ran; the previous PMSS_DRY_RUN value is restored afterwards.
        $marker = $this->pmssMakeTempDir('pmss-runstep-dry-').'/ran';
        $this->pmssWithEnv(['PMSS_DRY_RUN' => '1'], function () use ($marker): void {
            runStep('Dry run noop', 'touch '.escapeshellarg($marker));
        });
        $this->assertFalse(file_exists($marker), 'the command must not run in dry run');
        $this->assertTrue(empty($GLOBALS['PMSS_LAST_COMMAND_OUTPUT']['stdout'] ?? ''), 'stdout should be empty in dry run');
        $this->assertEquals('SKIP', $GLOBALS['PMSS_PROFILE'][0]['status']);
    }

    public function testStdoutStderrTruncated(): void
    {
        self::$logMessages = [];
        $this->pmssResetRuntimeProfile();
        // The PHP running the suite, not whichever php is first on PATH.
        runStep('Echo long', escapeshellarg(PHP_BINARY).' -r '.escapeshellarg('fwrite(STDOUT, str_repeat("x", 1000)); fwrite(STDERR, str_repeat("y", 1000));'));
        $profile = $GLOBALS['PMSS_PROFILE'][0];
        $this->assertTrue(strlen($profile['stdout_excerpt']) > 0 && strlen($profile['stderr_excerpt']) > 0, 'both streams should leave an excerpt');
        $this->assertTrue(strlen($profile['stdout_excerpt']) <= 300, 'stdout excerpt should be truncated');
        $this->assertTrue(strlen($profile['stderr_excerpt']) <= 300, 'stderr excerpt should be truncated');
    }
}
