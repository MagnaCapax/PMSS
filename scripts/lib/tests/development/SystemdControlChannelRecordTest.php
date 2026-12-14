<?php
/** Verify boot-local control-channel record persistence using private fixtures. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/systemdControlChannel.php';

class SystemdControlChannelRecordTest extends TestCase
{
    public function setUp(): void
    {
        $this->pmssTrackEnvOverrides(['PMSS_RUNTIME_DIR' => $this->pmssMakeTempDir('control-record-').'/runtime']);
    }

    private function record(): array
    {
        return json_decode(file_get_contents(\pmssSystemdControlChannelRecordPath()), true);
    }

    public function testFirstAndSecondFailuresKeepFirstTimestampAndSetModes(): void
    {
        $before = time();
        $this->assertTrue(\pmssSystemdControlChannelRecordIo('systemctl_version'));
        $path = \pmssSystemdControlChannelRecordPath();
        $first = $this->record();
        $this->assertSame(1, $first['consecutive_failures']);
        $this->assertSame('systemctl_version', $first['reason']);
        $this->assertTrue($first['first_failed_at'] >= $before && $first['last_failed_at'] <= time());
        $this->assertSame($first['first_failed_at'], $first['last_failed_at']);
        $this->assertSame(0700, fileperms(dirname($path)) & 0777);
        $this->assertSame(0644, fileperms($path) & 0777);
        // Make preservation distinguishable without a timing-dependent sleep.
        $first['first_failed_at'] = 123;
        file_put_contents($path, json_encode($first));
        chmod(dirname($path), 0755);
        $this->assertTrue(\pmssSystemdControlChannelRecordIo('loginctl_sessions'));
        clearstatcache();
        $second = $this->record();
        $this->assertSame(2, $second['consecutive_failures']);
        $this->assertSame(123, $second['first_failed_at']);
        $this->assertSame('loginctl_sessions', $second['reason']);
        $this->assertSame(0755, fileperms(dirname($path)) & 0777);
    }

    public function testInvalidRecordsRestartAtOneAndCounterStaysAnInteger(): void
    {
        $path = \pmssSystemdControlChannelRecordPath();
        mkdir(dirname($path), 0700);
        foreach (['', '{', '[]', '{"consecutive_failures":9}',
            '{"consecutive_failures":"2","first_failed_at":1,"last_failed_at":2,"reason":"systemctl_version"}'] as $invalid) {
            file_put_contents($path, $invalid);
            $this->assertTrue(\pmssSystemdControlChannelRecordIo('systemctl_version'));
            $this->assertSame(1, $this->record()['consecutive_failures']);
        }
        $record = $this->record();
        $record['consecutive_failures'] = PHP_INT_MAX;
        file_put_contents($path, json_encode($record));
        $this->assertTrue(\pmssSystemdControlChannelRecordIo('systemctl_version'));
        $this->assertSame(PHP_INT_MAX, $this->record()['consecutive_failures']);
    }

    public function testClearIsIdempotentAndInvalidReasonsDoNotWrite(): void
    {
        $this->assertTrue(\pmssSystemdControlChannelRecordIo(''));
        $this->assertSame(false, \pmssSystemdControlChannelRecordIo('unknown'));
        $this->assertTrue(\pmssSystemdControlChannelRecordIo('systemctl_version'));
        $this->assertTrue(\pmssSystemdControlChannelRecordIo(''));
        $this->assertSame(false, is_file(\pmssSystemdControlChannelRecordPath()));
        $this->assertTrue(\pmssSystemdControlChannelRecordIo(''));
    }

    public function testBlockedDirectoryMakesWriteFailWithoutChangingRecoveryResult(): void
    {
        file_put_contents((string) getenv('PMSS_RUNTIME_DIR'), 'blocked');
        $logs = [];
        $this->assertSame(1, \pmssSystemdControlChannelCheck(
            static function (): array { return ['rc' => 1]; },
            static function (): int { return 124; },
            $this->pmssMakeArrayLogger($logs), 'pmssSystemdControlChannelRecordIo'
        ));
        $this->assertSame(1, count(array_filter($logs, static function ($line): bool { return strpos($line, '[WARN]') === 0; })));
    }

    public function testCronEntryPassesRealRecordIo(): void
    {
        $this->pmssAssertRepoFileContainsString('scripts/cron/systemdControlChannelCheck.php',
            "pmssSystemdControlChannelCheck('pmssCommandCapture', 'runStep', \$log, 'pmssSystemdControlChannelRecordIo')");
    }
}
