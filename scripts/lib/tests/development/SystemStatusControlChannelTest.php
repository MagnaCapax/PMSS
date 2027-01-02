<?php
/** Verify system-only control-channel status grades using injected record reads. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/SystemStatusTestCase.php';

class SystemStatusControlChannelTest extends SystemStatusTestCase
{
    public function testFullReportAddsOneSystemOnlyRowWithoutManagerCommands(): void
    {
        $context = $this->pmssStatusContext([
            'runCommand' => static function (): void { throw new \RuntimeException('unexpected command'); },
        ] + self::pmssMakeCallbacks(['readFile' => '', 'readLink' => '', 'isFile' => false,
            'isDir' => false, 'isExecutable' => false, 'pathExists' => false, 'isLink' => false, 'filePerms' => false]));
        $names = array_column(\pmssStatusChecks($context, true), 'name');
        $position = array_search('systemd control channel', $names, true);
        $this->assertSame(1, count(array_keys($names, 'systemd control channel', true)));
        $this->assertSame('CLI symlink: pyLoad', $names[$position - 1]);
        $this->assertSame('Component: os.codename', $names[$position + 1]);
        $context['isFile'] = static function (string $path): bool {
            if ($path !== '/fixture/sources.list') throw new \RuntimeException('unexpected system probe');
            return false;
        };
        $this->assertSame(false, in_array('systemd control channel', array_column(\pmssStatusChecks($context, false), 'name'), true));
    }

    public function testMissingRecordIsOkWithoutReadingOrClaimingHealth(): void
    {
        $this->assertSame(\pmssStatus('systemd control channel', 'OK', 'no failure record'),
            \pmssSystemStatusControlChannelCheck(static function (): bool { return false; },
                static function (): void { throw new \RuntimeException('unexpected read'); }));
    }

    public function testUnreadableAndMalformedRecordsWarn(): void
    {
        $valid = ['consecutive_failures' => 1, 'first_failed_at' => 100, 'last_failed_at' => 200, 'reason' => 'systemctl_version'];
        $invalid = [false, '', '{', 'null', '[]'];
        foreach (\pmssTestingFieldMutations($valid, ['consecutive_failures', 'first_failed_at', 'last_failed_at'],
            [0, -1, '1', 1.5, null, true]) as [, $record])
            $invalid[] = json_encode($record);
        $invalid[] = json_encode(array_replace($valid, ['reason' => 'unknown']));
        foreach ($invalid as $contents) {
            $this->assertSame('WARN', \pmssSystemStatusControlChannelCheck(static function (): bool { return true; },
                static function () use ($contents) { return $contents; })['status']);
        }
    }

    public function testEveryValidRecordIsErrWithAllFieldsAndLogName(): void
    {
        foreach ([1, 2, 20] as $count) {
            foreach (['systemctl_version', 'loginctl_sessions'] as $reason) {
                $path = \pmssSystemdControlChannelRecordPath();
                $check = \pmssSystemStatusControlChannelCheck(function ($actual) use ($path): bool {
                    $this->assertSame($path, $actual); return true;
                }, function ($actual) use ($path, $count, $reason): string {
                    $this->assertSame($path, $actual);
                    return json_encode(['consecutive_failures' => $count, 'first_failed_at' => 100, 'last_failed_at' => 200, 'reason' => $reason]);
                });
                $this->assertSame('ERR', $check['status']);
                $this->assertStringContainsAllStrings(['consecutive_failures='.$count, 'reason='.$reason,
                    'first_failed_at=100', 'last_failed_at=200', 'systemdControlChannelCheck.log'], $check['detail']);
            }
        }
    }
}
