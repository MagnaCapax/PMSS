<?php
/** Hermetic Docker config shape and unsafe-path diagnostics fixtures. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/agentDiagnostics/dockerDaemonConfig.php';

final class DockerDaemonConfigCheckTest extends TestCase
{
    public function testStartupDecisionAndExecOptsShapesLeaveFilesUnchanged(): void
    {
        $driver = 'native.cgroupdriver=cgroupfs';
        foreach ([
            ['{}', ''], ['{"debug":true}', ''], ['{"exec-opts":["'.$driver.'"]}', ''],
            ['{broken', 'invalid_json'], ['{"log-opts":{}}', 'lossy_json'],
            ['{"log-opts":{},"exec-opts":["'.$driver.'"]}', ''],
            ['{"exec-opts":["native.cgroupdriver=systemd"]}', ''],
            ['{"exec-opts":["'.$driver.'","native.cgroupdriver=systemd"]}', 'exec_opts_not_cgroupfs'],
            ['{"exec-opts":["'.$driver.'"," Native.CgroupDriver=systemd"]}', 'exec_opts_not_cgroupfs'],
            ['{"exec-opts":["unknown=value"]}', 'exec_opts_not_cgroupfs'],
            ['{"exec-opts":["missing-equals"]}', 'exec_opts_not_cgroupfs'],
            ['{"exec-opts":["native.cgroupdriver=CgroupFS"]}', 'exec_opts_not_cgroupfs'],
            ['{"exec-opts":[3]}', 'exec_opts_not_cgroupfs'],
            ['{"exec-opts":{"0":"'.$driver.'"}}', 'exec_opts_not_cgroupfs'],
            ['{"exec-opts":{"0":"native.cgroupdriver=systemd"}}', 'lossy_json'],
        ] as [$raw, $reason]) {
            $home = $this->pmssMakeTempDir('pmss-docker-config-check-');
            $path = $this->pmssWriteFile($home.'/.config/docker/daemon.json', $raw);
            clearstatcache();
            $before = [lstat($home), lstat(dirname($path)), lstat($path)];
            $result = \pmssDockerDaemonConfigInspect(['uid' => fileowner($home), 'dir' => $home]);
            $this->assertSame($reason, $result['reason'], $raw);
            $this->assertSame($raw, file_get_contents($path));
            $this->assertSame(['daemon.json'], array_values(array_diff(scandir(dirname($path)), ['.', '..'])));
            // Reads may update atime; all mutation-relevant metadata stays identical.
            foreach ([$home, dirname($path), $path] as $index => $entry) {
                clearstatcache(true, $entry);
                foreach (['ino', 'mode', 'nlink', 'uid', 'gid', 'size', 'mtime', 'ctime'] as $key) {
                    $this->assertSame($before[$index][$key], lstat($entry)[$key]);
                }
            }
        }
    }

    public function testMissingConfigAndDirectoriesAreClearAndNotCreated(): void
    {
        $home = $this->pmssMakeTempDir('pmss-docker-config-missing-');
        $account = ['uid' => fileowner($home), 'dir' => $home];
        foreach (['', '/.config', '/.config/docker'] as $suffix) {
            if ($suffix !== '') $this->pmssEnsureDir($home.$suffix, 0700);
            $before = scandir($home.$suffix);
            $this->assertSame(['reason' => '', 'exists' => false, 'mtime' => null], \pmssDockerDaemonConfigInspect($account));
            $this->assertSame($before, scandir($home.$suffix));
        }
    }

    public function testSymlinkedFileAndConfigDirectoryAreFindingsWithoutMutation(): void
    {
        foreach (['file', 'directory'] as $kind) {
            $home = $this->pmssMakeTempDir('pmss-docker-config-link-');
            $target = $this->pmssWriteFile($home.'/target/daemon.json', '{}');
            $this->pmssEnsureDir($home.'/.config', 0700);
            $link = $home.'/.config/docker';
            if ($kind === 'file') {
                $this->pmssEnsureDir($link, 0700);
                $link .= '/daemon.json';
            }
            $this->assertTrue(symlink($kind === 'file' ? $target : dirname($target), $link));
            $before = readlink($link);
            $result = \pmssDockerDaemonConfigInspect(['uid' => fileowner($home), 'dir' => $home]);
            $this->assertSame($kind === 'file' ? 'unsafe_config_file' : 'config_dir_not_directory', $result['reason']);
            $this->assertSame($before, readlink($link));
            $this->assertSame('{}', file_get_contents($target));
        }
    }

    public function testHardlinkedAndOversizedFilesAreUnchecked(): void
    {
        $home = $this->pmssMakeTempDir('pmss-docker-config-unchecked-');
        $path = $this->pmssWriteFile($home.'/.config/docker/daemon.json', '{}');
        $account = ['uid' => fileowner($home), 'dir' => $home];
        $this->assertTrue(link($path, $home.'/second-link'));
        $this->assertSame('unchecked', \pmssDockerDaemonConfigInspect($account)['reason']);
        $this->assertSame('{}', file_get_contents($path));
        unlink($home.'/second-link');
        $raw = str_repeat(' ', 1048577);
        $this->pmssWriteFile($path, $raw);
        $this->assertSame('unchecked', \pmssDockerDaemonConfigInspect($account)['reason']);
        $this->assertSame($raw, file_get_contents($path));
    }

    public function testMissingAccountAndHomeAreUnchecked(): void
    {
        $this->assertSame('unchecked', \pmssDockerDaemonConfigInspect(null)['reason']);
        $home = $this->pmssMakeTempDir('pmss-docker-config-account-');
        $this->assertSame('unchecked', \pmssDockerDaemonConfigInspect(['uid' => 1234, 'dir' => $home.'/absent'])['reason']);
    }
}
