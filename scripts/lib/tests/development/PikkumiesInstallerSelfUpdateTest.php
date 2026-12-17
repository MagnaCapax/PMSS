<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/**
 * etc/skel/bin/install-pikkumies.sh fetches its own newest copy and runs it only when line 1 is the bash
 * shebang and line 2 is the PMSS marker (ADR 0090, 2026-10-17 amendment). Editing either line would make
 * every self-update refuse silently, so both are pinned here, with the opt-out flag, the loop guard and the
 * bash run (/tmp is mounted noexec on PMSS servers).
 */
class PikkumiesInstallerSelfUpdateTest extends TestCase
{
    /** Run the installer on an existing checkout with a stub curl that serves $served (null: the download fails). */
    private function runSelfUpdate(?string $served, array $args): array
    {
        $root = $this->pmssMakeTempDir('pikkumies-selfupdate-', 0700);
        $home = $root.'/home';
        $this->pmssEnsureDir($root.'/tmp', 0700);
        $this->pmssEnsureDir($home.'/.mcxPikkumies/.git', 0700);
        $this->pmssWriteExecutableFile($home.'/.mcxPikkumies/pikkumies/bin/pikkumies', "#!/bin/sh\necho \"\$1 \${PIKKUMIES_SELF_TMP:+via-fetched}\" >> \"\$HOME/ran\"\n", 0700);
        $this->pmssWriteExecutableFile($root.'/bin/curl', "#!/bin/sh\necho called >> \"\$HOME/curl\"\n# a runaway self-update loop ends here instead of hanging the suite\n[ \"\$(wc -l < \"\$HOME/curl\")\" -le 3 ] || exit 22\n[ -f \"\$SERVED\" ] || exit 22\ncat \"\$SERVED\" > \"\$4\"\n", 0700);
        $this->pmssWriteExecutableFile($root.'/bin/wget', "#!/bin/sh\nexit 1\n", 0700);
        if ($served !== null) $this->pmssWriteFile($root.'/served', $served);
        $result = $this->pmssExecArgvCommand(array_merge(['env', '-i', 'HOME='.$home, 'TMPDIR='.$root.'/tmp', 'SERVED='.$root.'/served',
            'PATH='.$root.'/bin:/usr/bin:/bin', 'bash', $this->pmssRepoPath('etc/skel/bin/install-pikkumies.sh')], $args));
        $this->assertSame(0, $result['rc'], implode(' ', $result['lines']));
        return ['ran' => (string) @file_get_contents($home.'/ran'), 'curl' => is_file($home.'/curl') ? count(file($home.'/curl')) : 0, 'tmp' => glob($root.'/tmp/*') ?: []];
    }

    public function testSelfUpdateMarkersFlagsAndSyntax(): void
    {
        $path = $this->pmssRepoPath('etc/skel/bin/install-pikkumies.sh');
        $result = $this->pmssExecArgvCommand(['bash', '-n', $path]);
        $this->assertTrue($result['rc'] === 0, 'bash -n failed: '.implode(' ', $result['lines']));
        // A newer copy of this installer (what the repository serves) is adopted: the same steps run, from the fetched copy, which bash reads
        // because /tmp is mounted noexec on PMSS servers and the temporary file is not executable.
        $adopted = $this->runSelfUpdate((string) file_get_contents($path), []);
        $this->assertSame(1, $adopted['curl'], 'the fetched copy never fetches again');
        $this->assertSame("update via-fetched\ninstall via-fetched\n", $adopted['ran']);
        $this->assertSame([], $adopted['tmp'], 'the fetched copy removes itself');
        // Anything else served (an error page, a script with other first lines) is refused and this copy carries on.
        foreach (["<html>404</html>\n", "#!/bin/sh\n# PMSS: Pikkumies Installer\necho x\n", "#!/usr/bin/env bash\n# something else\necho x\n", null] as $served) {
            $refused = $this->runSelfUpdate($served, []);
            $this->assertSame("update \ninstall \n", $refused['ran'], json_encode($served));
            $this->assertSame([], $refused['tmp'], 'the refused download is removed');
        }
        // The opt-out flag and the loop guard never fetch.
        foreach (['--no-self-update', '--skip-update'] as $flag) {
            $kept = $this->runSelfUpdate((string) file_get_contents($path), [$flag]);
            $this->assertSame(0, $kept['curl'], $flag);
            $this->assertSame("update \ninstall \n", $kept['ran']);
        }
    }

    /**
     * A ~/.mcxPikkumies folder without its git checkout (files written back after the checkout went away) made the
     * clone fail. The installer keeps that folder under a new name with its files intact and clones fresh; with no
     * such folder it keeps nothing. Runs the real script in a temporary home with a stand-in git.
     */
    public function testLeftoverFolderIsKeptAndCloneProceeds(): void
    {
        $script = $this->pmssRepoPath('etc/skel/bin/install-pikkumies.sh');
        foreach ([true, false] as $leftover) {
            $root = $this->pmssMakeTempDir('pikkumies-installer-', 0700);
            $home = $root.'/home';
            $bin = $root.'/bin';
            $this->pmssEnsureDir($home, 0700);
            // Stand-in git: "clone ... DIR" fails like git on a non-empty DIR, else creates a checkout with a launcher.
            $this->pmssWriteExecutableFile($bin.'/git', "#!/bin/sh\nfor d; do :; done\n"
                ."if [ -e \"\$d\" ] && [ -n \"\$(ls -A \"\$d\")\" ]; then echo 'fatal: destination path exists and is not an empty directory' >&2; exit 128; fi\n"
                ."mkdir -p \"\$d/.git\" \"\$d/pikkumies/bin\"\n"
                ."printf '#!/bin/sh\\necho \"\$*\" > \"\$HOME/ran\"\\n' > \"\$d/pikkumies/bin/pikkumies\"\n"
                ."chmod 755 \"\$d/pikkumies/bin/pikkumies\"\n", 0700);
            if ($leftover) {
                $this->pmssWriteFile($home.'/.mcxPikkumies/keep.txt', 'customer file', 0700);
            }
            $result = $this->pmssExecArgvCommand(['env', '-i', 'HOME='.$home, 'PATH='.$bin.':/usr/bin:/bin',
                'bash', $script, '--no-self-update']);
            $kept = glob($home.'/.mcxPikkumies.kept-*') ?: [];
            $this->assertTrue($result['rc'] === 0, 'installer exited '.$result['rc'].': '.implode(' ', $result['lines']));
            $this->assertTrue(is_dir($home.'/.mcxPikkumies/.git'), 'the fresh checkout must exist');
            $this->assertTrue(trim((string) @file_get_contents($home.'/ran')) === 'install', 'the installer must run pikkumies install');
            if ($leftover) {
                $this->assertTrue(count($kept) === 1 && file_get_contents($kept[0].'/keep.txt') === 'customer file',
                    'the leftover folder must be kept with its files');
            } else {
                $this->assertTrue($kept === [], 'nothing is kept when there was no leftover folder');
            }
            $this->pmssExecArgvCommand(['rm', '-rf', '--', $root], [], '');
        }
    }

    /**
     * On an existing checkout the installer runs `pikkumies update` then `pikkumies install`. A person runs it, so the
     * update step carries PIKKUMIES_ATTENDED=1 and Pikkumies builds its runtime as `install` would, instead of refusing
     * with the daily cron's reserve and then reporting "building" (Pikkumies ADR-0013 addendum 2026-11-14).
     */
    public function testUpdateStepRunsAttended(): void
    {
        $root = $this->pmssMakeTempDir('pikkumies-installer-', 0700);
        $home = $root.'/home';
        $launcher = $home.'/.mcxPikkumies/pikkumies/bin/pikkumies';
        $this->pmssEnsureDir($home.'/.mcxPikkumies/.git', 0700);
        $this->pmssEnsureDir(dirname($launcher), 0700);
        $this->pmssWriteExecutableFile($launcher, "#!/bin/sh\necho \"\$1 \${PIKKUMIES_ATTENDED:-unset}\" >> \"\$HOME/ran\"\n", 0700);
        $result = $this->pmssExecArgvCommand(['env', '-i', 'HOME='.$home, 'PATH=/usr/bin:/bin',
            'bash', $this->pmssRepoPath('etc/skel/bin/install-pikkumies.sh'), '--no-self-update']);
        $ran = trim((string) @file_get_contents($home.'/ran'));
        $this->pmssExecArgvCommand(['rm', '-rf', '--', $root], [], '');
        $this->assertTrue($result['rc'] === 0, 'installer exited '.$result['rc'].': '.implode(' ', $result['lines']));
        $this->assertTrue($ran === "update 1\ninstall unset", 'the update step must run attended, then install: '.json_encode($ran));
    }
}
