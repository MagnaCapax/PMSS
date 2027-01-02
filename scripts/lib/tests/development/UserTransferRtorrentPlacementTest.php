<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/userTransfer.php';

/** After a transfer the restart script, and the rTorrent it leaves running, belong to the account's slice. */
class UserTransferRtorrentPlacementTest extends TestCase
{
    public function testRestartRunsInTheAccountSliceWithoutTheTransferVariable(): void
    {
        $this->assertSame(['slice=user-1001.slice user=fixtur01 transfer=unset home=yes', true], $this->restart(0));
    }

    public function testFailedRestartScriptStillStopsTheVerification(): void
    {
        $this->assertSame(['slice=user-1001.slice user=fixtur01 transfer=unset home=yes', false], $this->restart(7));
    }

    public function testAccountWithoutAUidStartsNothing(): void
    {
        $this->assertSame(['', false], $this->restart(0, 'fixtur02'));
    }

    /** Run the real restart against stand-in system tools; return what the started script saw and whether it was verified. */
    private function restart(int $scriptRc, string $user = 'fixtur01'): array
    {
        $home = $this->pmssMakeTempDir('pmss-transfer-placement-', 0700);
        $this->pmssWriteFile($home.'/.rtorrentRestart.php', '<?php file_put_contents("seen", "slice=".(getenv("FAKE_SLICE") ?: "none")'
            .'." user=".getenv("FAKE_USER")." transfer=".(getenv("PMSS_USER_TRANSFER_PASSWORD") === false ? "unset" : "set")'
            .'." home=".(getcwd() === __DIR__ ? "yes" : "no")); exit('.$scriptRc.');', 0700);
        $bin = $this->pmssWriteExecutableFiles($home.'/bin', [
            'id' => "#!/bin/sh\n[ \"\$2\" = fixtur01 ] && echo 1001\n",
            'systemctl' => "#!/bin/sh\nexit 0\n",
            'systemd-run' => "#!/bin/sh\nfor a; do shift; case \"\$a\" in --slice=*) FAKE_SLICE=\${a#--slice=}; export FAKE_SLICE ;; --) break ;; esac; done\nexec \"\$@\"\n",
            'su' => "#!/bin/sh\nFAKE_USER=\$1 exec sh -c \"\$3\"\n",
        ]);
        [, $output] = $this->pmssCaptureStdout(function () use ($home, $user): void {
            \pmssUserTransferRunRtorrentRestart($home, $user, function (string $label, string $command): int {
                return $this->pmssExecShellCommand($command)['rc'];
            });
        }, $this->pmssPathPrefixedEnvironment($bin, ['PMSS_USER_TRANSFER_PASSWORD' => 'fixture', 'FAKE_SLICE' => null]));

        return [$this->pmssReadFileOrEmpty($home.'/seen'), strpos($output, 'restart verification') !== false];
    }
}
