<?php
/** A permission pass runs with the account's own mounts detached in a namespace of its own (ADR 0417, issue #1268). */
declare(strict_types=1);

namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/user/permissionsMounts.php';

final class UserPermissionsMountsTest extends TestCase
{
    /** @return array{0:string,1:string,2:string} base directory, home, mountinfo with one FUSE mount below the home */
    private function fixture(): array
    {
        $base = $this->pmssMakeTempDir('pmss-permissions-mounts-');
        $home = $base.'/fixtur01';
        mkdir($home);
        $this->pmssWriteFile($base.'/mountinfo', $this->row($home.'/mnt/remote'));
        // The real unshare needs root; the stub keeps its contract: run the command after "--".
        $this->pmssWriteExecutableFile($base.'/bin/unshare', <<<'SH'
#!/bin/sh
printf '%s ' "$@" | cut -d' ' -f1-4 >> "$PMSS_TEST_LOG"
[ "${PMSS_TEST_UNSHARE_FAIL:-0}" = 0 ] || exit 1
while [ "$1" != -- ]; do shift; done
shift
exec "$@"
SH
        );
        $this->pmssWriteExecutableFile($base.'/pass', <<<'SH'
#!/bin/sh
printf 'pass user=%s cwd=%s detached=%s\n' "$1" "$(pwd)" "$PMSS_USER_PERMISSIONS_DETACHED" >> "$PMSS_TEST_LOG"
exit "${PMSS_TEST_PASS_RC:-0}"
SH
        );
        return [$base, $home, $base.'/mountinfo'];
    }

    private function row(string $target): string
    {
        return '25 1 0:42 / '.$target." rw,nosuid shared:7 - fuse.rclone remote: rw,user_id=1001\n";
    }

    /** Run pmssUserPermissionsDetachedRun() in its own process; returns its result, the user log and the step log. */
    private function detachedRun(string $base, string $home, array $env = []): array
    {
        $code = $this->pmssUserLogStub().' $r = pmssUserPermissionsDetachedRun("fixtur01", '.var_export($home, true).', '
            .var_export($base.'/pass', true).', '.var_export($base.'/mountinfo', true).'); echo json_encode([$r, count($GLOBALS["logged"] ?? [])]);';
        $source = preg_replace('/^<\?php|^require_once [^\n]+$/m', '', (string) file_get_contents($this->pmssRepoPath('scripts/lib/user/permissionsMounts.php')));
        $source = str_replace('__DIR__', var_export($this->pmssRepoPath('scripts/lib/user'), true), $source);
        @unlink($base.'/log');
        $run = $this->pmssExecShellCommand($this->pmssBuildInlinePhpCommand($source.$code),
            $env + ['PATH' => $base.'/bin:'.getenv('PATH'), 'PMSS_TEST_LOG' => $base.'/log']);
        return [json_decode(trim((string) strrchr("\n".trim($run['output']), "\n")), true), (string) @file_get_contents($base.'/log')];
    }

    private function pmssUserLogStub(): string
    {
        return 'function pmssUserLog($user, $message) { $GLOBALS["logged"][] = $message; }';
    }

    public function testOnlyMountsStrictlyBelowTheHomeCount(): void
    {
        [$base, $home] = $this->fixture();
        foreach ([
            [$this->row($home.'/mnt/remote'), true],
            [$this->row($home.'/with\\040space'), true],
            [$this->row($home), false],
            [$this->row($home.'2/mnt'), false],
            [$this->row('/'), false],
            ["\n", false],
            ['', false],
        ] as [$table, $expected]) {
            $this->pmssWriteFile($base.'/table', $table);
            $this->assertSame($expected, \pmssUserPermissionsHomeHasMounts($home, $base.'/table'), $table);
        }
        $this->assertFalse(\pmssUserPermissionsHomeHasMounts($home, $base.'/absent'));
    }

    public function testThePassRunsInASlaveNamespaceAndItsStatusIsReturned(): void
    {
        [$base, $home] = $this->fixture();
        foreach ([0, 1] as $status) {
            [$result, $log] = $this->detachedRun($base, $home, ['PMSS_TEST_PASS_RC' => (string) $status]);
            $this->assertSame([$status, 0], $result);
            $this->assertSame(str_repeat("--mount --propagation slave --\n", 2)."pass user=fixtur01 cwd=/ detached=1\n", $log);
        }
    }

    public function testAPassThatCannotBePreparedIsLeftToTheCallerAndLogged(): void
    {
        [$base, $home] = $this->fixture();
        // No namespace: the pass never starts, the caller runs it in place.
        [$result, $log] = $this->detachedRun($base, $home, ['PMSS_TEST_UNSHARE_FAIL' => '1']);
        $this->assertSame([null, 1], $result);
        $this->assertFalse(strpos($log, 'pass '), $log);
        // The home cannot be entered, so nothing may be detached or repaired from there.
        rmdir($home);
        [$result, $log] = $this->detachedRun($base, $home);
        $this->assertSame([null, 1], $result);
        $this->assertFalse(strpos($log, 'pass '), $log);
    }

    public function testAMountLostOutsideTheHomeStopsTheDetachedPass(): void
    {
        [$base, $home] = $this->fixture();
        // The second reading of the mounts outside the home lacks one: the detach hit something else.
        $this->pmssWriteExecutableFile($base.'/bin/awk', "#!/bin/sh\n[ -e \"\$PMSS_TEST_LOG.seen\" ] || echo /run\n: > \"\$PMSS_TEST_LOG.seen\"\n");
        [$result, $log] = $this->detachedRun($base, $home);
        $this->assertSame([null, 1], $result);
        $this->assertTrue(file_exists($base.'/log.seen'), 'the mounts outside the home are read');
        $this->assertFalse(strpos($log, 'pass '), $log);
    }

    public function testNoMountsOrAnAlreadyDetachedPassRunsInPlace(): void
    {
        [$base, $home, $mountinfo] = $this->fixture();
        $this->assertSame([[null, 0], ''], $this->detachedRun($base, $home, ['PMSS_USER_PERMISSIONS_DETACHED' => '1']));
        $this->pmssWriteFile($mountinfo, $this->row('/'));
        $this->assertSame([[null, 0], ''], $this->detachedRun($base, $home));
    }
}
