<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/systemStatus.php';

/** systemTest must flag a configured OpenVPN server that is restart-looping or down. */
class SystemStatusOpenvpnServiceTest extends TestCase
{
    /** Build `systemctl show` output for openvpn@openvpn. */
    private function showOutput(string $active, string $sub, string $load = 'loaded', string $unitFile = 'enabled', string $restarts = '0'): string
    {
        return "LoadState=$load\nActiveState=$active\nSubState=$sub\nUnitFileState=$unitFile\nNRestarts=$restarts";
    }

    /** Run the check with a config file that exists and one canned systemctl answer. */
    private function check(string $showOutput, bool $configured = true, array &$commands = []): ?array
    {
        $isFile = static function (string $path) use ($configured): bool { return $configured && $path === '/etc/openvpn/openvpn.conf'; };
        $runCommand = static function (string $command) use ($showOutput, &$commands): string {
            $commands[] = $command;
            return $showOutput;
        };

        return \pmssSystemStatusOpenvpnServiceCheck($isFile, $runCommand);
    }

    public function testRunningServiceIsOk(): void
    {
        $this->assertSame(
            ['name' => 'OpenVPN service', 'status' => 'OK', 'detail' => 'openvpn@openvpn active (running)'],
            $this->check($this->showOutput('active', 'running'))
        );
    }

    public function testRestartLoopWarnsWithStateAndRestartCount(): void
    {
        $check = $this->check($this->showOutput('activating', 'auto-restart', 'loaded', 'enabled', '746589'));

        $this->assertSame('WARN', $check['status']);
        $this->assertStringContainsAllStrings([
            'openvpn@openvpn activating (auto-restart)',
            '746589 automatic restarts',
            'journalctl -u openvpn@openvpn',
        ], $check['detail']);
    }

    public function testFailedAndStoppedEnabledServicesWarn(): void
    {
        $this->assertSame('WARN', $this->check($this->showOutput('failed', 'failed'))['status']);
        $this->assertSame('WARN', $this->check($this->showOutput('inactive', 'dead', 'loaded', 'enabled'))['status']);
        $this->assertSame('WARN', $this->check($this->showOutput('active', 'exited'))['status']);
    }

    public function testNothingToJudgeAddsNoRow(): void
    {
        $commands = [];
        $this->assertSame(null, $this->check($this->showOutput('active', 'running'), false, $commands), 'no server config');
        $this->assertSame([], $commands, 'no systemctl call without a server config');
        $this->assertSame(null, $this->check($this->showOutput('inactive', 'dead', 'not-found', ''), true), 'unit not installed');
        $this->assertSame(null, $this->check($this->showOutput('inactive', 'dead', 'loaded', 'disabled'), true), 'stopped and disabled on purpose');
        $this->assertSame(null, $this->check(''), 'no systemd answer');
        $this->assertSame(null, $this->check("Failed to connect to bus\n"), 'unparseable answer');
    }

    public function testSystemctlIsAskedOnceAboutTheOpenvpnUnitOnly(): void
    {
        $commands = [];
        $this->check($this->showOutput('active', 'running'), true, $commands);

        $this->assertSame(1, count($commands));
        $this->assertStringContainsAllStrings(['systemctl show openvpn@openvpn', '-p ActiveState', '-p NRestarts'], $commands[0]);
    }
}
