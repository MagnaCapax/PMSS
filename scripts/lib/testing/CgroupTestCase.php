<?php
/** Hermetic cgroup manager fixtures sharing one simulated system boundary. @license GPL-3.0-only */
namespace PMSS\Testing;

require_once __DIR__.'/../tests/common/TestCase.php';
require_once __DIR__.'/../cgroup/Manager.php';

use PMSS\Cgroup\Manager;
use PMSS\Cgroup\SystemInterface;
use PMSS\Tests\TestCase;

/** Record system observations without invoking commands or reading host files. */
class CgroupSystemStub implements SystemInterface
{
    public $cgroupMode = 'v2';
    public $users = ['testuser' => 1000, 'other' => 1001];
    public $files = [];
    public $commands = [];
    public $executedCommands = [];
    public $totalMemMiB = 16384; // 16 GB default
    public $findmnt = [];
    public $deviceDefault = '/dev/sda';
    public $events = [];
    public $resolved = false;
    public $rootChecks = 0;

    public function getCgroupMode(): string { $this->events[] = 'mode'; return $this->cgroupMode; }
    public function getUid(string $user): int { $this->events[] = 'uid:'.$user; return $this->users[$user] ?? -1; }
    public function execute(string $command): ?string
    {
        $this->events[] = 'execute:'.$command;
        $this->executedCommands[] = $command;
        // Keep insertion-order substring matching, including explicit null responses.
        foreach ($this->commands as $key => $value) {
            if (strpos($command, $key) !== false) return $value;
        }
        return null;
    }
    public function readFile(string $path): ?string { $this->events[] = 'read:'.$path; return $this->files[$path] ?? null; }
    public function getTotalMemoryMiB(): int { $this->events[] = 'memory'; return $this->totalMemMiB; }
    public function resolveDevice(string $device): string
    {
        $this->events[] = 'device:'.$device;
        $this->resolved = true;
        return $this->findmnt[$device] ?? $this->deviceDefault;
    }
    public function requireRoot(): void { $this->events[] = 'root'; ++$this->rootChecks; }
}

/** Share policy-directory setup and CLI result assertions without changing the runner. */
abstract class CgroupTestCase extends TestCase
{
    /** @var CgroupSystemStub|null */
    protected $sys;
    /** @var Manager|null */
    protected $mgr;
    /** @var string */
    protected $configDir = '';

    /** Lazily initialize fixtures for callers that bypass setUp(). */
    protected function ensureManager(): void
    {
        if ($this->configDir === '') {
            $this->pmssAssignTempDirProperty('configDir', 'pmss-cgroup-config-', 0700);
            $this->pmssTrackEnvOverrides(['PMSS_CONFIG_DIR' => $this->configDir, 'PMSS_DRY_RUN' => null]);
        }
        if ($this->sys === null || $this->mgr === null) {
            $this->sys = new CgroupSystemStub();
            $this->mgr = new Manager($this->sys);
        }
    }

    protected function setUp(): void
    {
        $this->sys = null;
        $this->mgr = null;
        $this->configDir = '';
        $this->ensureManager();
    }

    /** Prepend the entrypoint name and preserve the existing result record. */
    protected function runMgr(array $args)
    {
        $this->ensureManager();
        array_unshift($args, 'userConfigCgroup.php');
        list($rc, $out) = $this->pmssCaptureStdout(function () use ($args) { return $this->mgr->run($args); });
        return ['rc' => $rc, 'out' => $out];
    }

    /** Run the manager and assert the common rc/output contract. */
    protected function assertRunOutput(array $args, array $required = array(), array $forbidden = array(), int $expectedRc = 0): array
    {
        $res = $this->runMgr($args);
        $this->assertEquals($expectedRc, $res['rc']);
        $this->assertStringContainsAndOmitsStrings($required, $forbidden, $res['out']);
        return $res;
    }
}
