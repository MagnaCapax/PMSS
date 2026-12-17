<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/systemPrep.php';
require_once dirname(__DIR__, 2).'/update/services/mountHardening.php';
require_once dirname(__DIR__, 2).'/update/services/quota.php';

/**
 * Guards the cgroup-v2 + hidepid=2 tenant-isolation invariant.
 *
 * Origin: on 2026-06-30 a `gid=proc` /proc exemption (proc-group bypass) was
 * applied live to make the per-user systemd manager start under cgroup v2 +
 * hidepid=2 (systemd issue 12955). That exemption grants any member of the
 * exempted group FULL cross-tenant /proc visibility — a privacy hole (MISSION
 * cardinal value: liberty/privacy). ADR-0027 rejected it and chose the
 * manager-independent path instead. These tests structurally forbid the hole
 * from re-entering the codebase and forbid any weakening of hidepid=2.
 */
class ProcHidepidIsolationGuardTest extends TestCase
{
    public function testProcMountEnforcesHidepid2WithoutGidBypass(): void
    {
        // Boot convergence leaves /proc with hidepid=2 and no group exemption, in the fstab and in the live remount.
        foreach (["proc /proc proc defaults,hidepid=1,gid=proc 0 0\n", "proc /proc proc defaults,gid=1065 0 0\n", "UUID=abc /home ext4 defaults 0 0\n"] as $before) {
            $dir = $this->pmssMakeTempDir('pmss-hidepid-boot-', 0700);
            $this->pmssWriteFiles($dir, ['fstab' => $before, 'grub' => "GRUB_CMDLINE_LINUX_DEFAULT=\"quiet\"\n", 'lsm' => "capability,bpf\n"]);
            $this->pmssTrackEnvOverrides(['PMSS_DRY_RUN' => '1', 'PMSS_SECURITY_LSM_PATH' => $dir.'/lsm'], true);
            $this->pmssResetRuntimeProfile();
            \pmssEnsureBootDefaults(self::pmssMakeCallbacks(['log' => null])['log'], $dir.'/fstab', $dir.'/grub', '');

            $procLines = array_values(preg_grep('~\s/proc\s~', file($dir.'/fstab')));
            $this->assertSame(1, count($procLines), 'One /proc mount line for '.trim($before));
            $this->assertSame(['proc', '/proc', 'proc', 'defaults,hidepid=2', '0', '0'], preg_split('/\s+/', trim($procLines[0])));
            $remount = (string) $this->pmssFindProfileCommand('Remounting /proc');
            $this->assertStringContainsString('remount,hidepid=2', $remount);
            $this->assertStringNotContainsString('gid=', $remount);
        }
    }


    public function testHostEnvironmentAdvisoryDoesNotSuggestRemovingHidepid(): void
    {
        // Run the cgroup step on a cgroup v2 host with fixture mountinfo text. hidepid is a super option (the last field
        // after " - "), printed as a number by older kernels and as a word by newer ones; optional fields vary in number.
        $proc = '25 29 0:23 / /proc rw,nosuid,nodev,noexec,relatime';
        $cases = [
            'no hidepid' => [$proc.' shared:11 - proc proc rw', false],
            'hidepid=0' => [$proc.' shared:11 - proc proc rw,hidepid=0', false],
            'hidepid=off' => [$proc.' shared:11 - proc proc rw,hidepid=off', false],
            'hidepid=2' => [$proc.' shared:11 - proc proc rw,hidepid=2', true],
            'hidepid=1' => [$proc.' shared:11 - proc proc rw,hidepid=1', true],
            'word form invisible' => [$proc.' shared:11 - proc proc rw,hidepid=invisible', true],
            'word form noaccess' => [$proc.' shared:11 - proc proc rw,hidepid=noaccess', true],
            'word form ptraceable' => [$proc.' shared:11 - proc proc rw,hidepid=ptraceable', true],
            'with the group option' => [$proc.' shared:11 - proc proc rw,gid=5,hidepid=2,subset=pid', true],
            'no optional fields' => [$proc.' - proc proc rw,hidepid=2', true],
            'three optional fields' => [$proc.' shared:11 master:3 propagate_from:2 - proc proc rw,hidepid=invisible', true],
            'a bind mount of /proc/sys is not the /proc mount' => [$proc." - proc proc rw\n30 25 0:23 /sys /proc/sys ro - proc proc rw,hidepid=2", false],
            'another mount whose root is /proc is not the /proc mount' => [$proc." - proc proc rw\n40 26 0:23 /proc /mnt/view rw - proc proc rw,hidepid=2", false],
            'the last /proc mount covers the earlier ones' => [$proc." - proc proc rw,hidepid=2\n".$proc.' - proc proc rw', false],
            'another filesystem at /proc is not procfs' => [$proc.' - tmpfs tmpfs rw,hidepid=2', false],
            'hidepid only on the covering mount' => [$proc." - proc proc rw\n".$proc.' - proc proc rw,hidepid=2', true],
        ];
        $root = $this->pmssMakeTempDir('pmss-hidepid-advisory-');
        $tool = $this->pmssWriteFile($root.'/dockerd-rootless-setuptool.sh', "#!/bin/sh\n");
        $advisory = function (string $mode, string $mountinfo, string $toolPath) use ($root): array {
            $messages = [];
            $path = $this->pmssWriteFile($root.'/mountinfo', $mountinfo."\n");
            $this->pmssWithEnv(['PMSS_CGROUP_MODE' => $mode], function () use (&$messages, $path, $toolPath): void {
                \pmssEnsureCgroupsConfigured($this->pmssMakeArrayLogger($messages), $path, $toolPath);
            });
            return array_values(array_filter($messages, static function (string $message): bool { return strpos($message, 'hidepid>0') !== false; }));
        };
        foreach ($cases as $label => [$mountinfo, $expected]) {
            $lines = $advisory('v2', $mountinfo, $tool);
            $this->assertSame($expected ? 1 : 0, count($lines), $label);
            if ($expected) {
                $this->assertStringContainsString('Do NOT remount /proc without hidepid', $lines[0], $label);
                $this->assertStringNotContainsString('Consider remounting', $lines[0], $label);
            }
        }
        $this->assertSame([], $advisory('v2', $proc.' - proc proc rw,hidepid=2', $root.'/missing-tool'), 'Without rootless Docker there is nothing to advise');
    }

    public function testNoProcGroupHidepidBypassAnywhereInScripts(): void
    {
        // Generalized invariant: the proc-group / gid=proc hidepid bypass must
        // not appear in ANY script, not only the two /proc files above — a
        // future file could reintroduce it. Scan the whole scripts/ tree.
        $root = $this->pmssRepoPath('scripts');
        $offenders = [];
        foreach ($this->pmssRepoFiles('scripts', '/\.(?:php|sh)$/D') as $file) {
            $path = $file->getPathname();
            if (strpos($path, '/tests/') !== false) {
                continue; // this guard legitimately names the forbidden patterns
            }
            $src = @file_get_contents($path);
            if ($src === false) {
                continue;
            }
            if ($this->hasProcGroupExemption($src, $path === $root.'/lib/update/systemPrep/isolationRecheck.php')) {
                $offenders[] = substr($path, strlen($root) + 1);
            }
        }
        sort($offenders);
        $this->assertSame(
            [],
            $offenders,
            'Proc-group / gid=proc hidepid bypass (cross-tenant /proc exposure hole, ADR-0027) found in: '.implode(', ', $offenders)
        );
    }

    public function testGroupOptionDetectionOnlyAllowsTheExactRuntimeReset(): void
    {
        $reset = "'mount -o remount,hidepid=2,gid=0 /proc'";
        $this->assertFalse($this->hasProcGroupExemption($reset, true));
        $this->assertTrue($this->hasProcGroupExemption($reset, false));
        foreach (['hidepid=2,gid=1065', 'gid=1065,hidepid=2', 'hidepid=2,gid=01',
            'hidepid=2,gid=00', 'hidepid=2,gid=proc', 'hidepid=2,gid=0,nosuid',
            'groupadd proc', 'mount -o gid=proc /proc'] as $options) {
            $source = '<?php $command = '.var_export('mount -o '.$options.' /proc', true).';';
            $this->assertTrue($this->hasProcGroupExemption($source, true), $options);
        }
        $this->assertTrue($this->hasProcGroupExemption($reset."; mount -o hidepid=2,gid=1065 /proc", true));
    }

    /** Preserve the existing detection, allowing only the guard's exact reset command. */
    private function hasProcGroupExemption(string $source, bool $allowReset): bool
    {
        if ($allowReset) $source = str_replace("'mount -o remount,hidepid=2,gid=0 /proc'", '', $source);
        return preg_match('/groupadd\s+(?:-\S+\s+)*proc\b/', $source) === 1
            || preg_match('/\b(?:hidepid=\S*,\S*gid=|gid=\S*,\S*hidepid=)/', $source) === 1
            || preg_match('#\b(?:mount|remount)\b[^\n\r]*\bgid=proc\b#', $source) === 1;
    }
}
