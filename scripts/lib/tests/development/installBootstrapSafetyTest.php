<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class installBootstrapSafetyTest extends TestCase
{
    /** @var string */
    private $script;

    protected function setUp(): void
    {
        $this->script = $this->pmssReadRepoFile('install.sh');
    }

    public function testSnapshotCleanupAvoidsWildcardDelete(): void
    {
        $root = $this->pmssMakeTempDir('pmss-install-cleanup-');
        $this->pmssWriteFiles($root, ['PMSS/scripts/x.php' => '', 'PMSS-keep/data' => 'k', 'PMSS2' => 'k', 'PMSS.tar.gz.keep' => 'k', 'outside' => 'k']);
        symlink($root.'/outside', $root.'/PMSS.tar.gz');
        // The installer hard-codes /tmp/PMSS; the probe points the same function at the fixture directory.
        $function = str_replace('/tmp/PMSS', $root.'/PMSS', $this->pmssExtractShellFunction($this->script, 'cleanup_snapshot_workspace'));
        $this->pmssWriteFile($root.'/run.sh', "log_error() { echo \"ERROR \$*\"; }\n".$function."\ncleanup_snapshot_workspace\n");
        $result = $this->pmssExecShellCommand('cd '.escapeshellarg($root).' && bash run.sh');
        $this->assertSame(0, $result['rc'], $result['output']);
        $this->assertFalse(file_exists($root.'/PMSS') || is_link($root.'/PMSS.tar.gz'), 'Snapshot paths are removed');
        foreach (['PMSS-keep/data', 'PMSS2', 'PMSS.tar.gz.keep', 'outside'] as $kept) {
            $this->assertTrue(file_exists($root.'/'.$kept), 'Look-alike or link target must survive: '.$kept);
        }
    }

    public function testSnapshotTreeValidatedBeforeStaging(): void
    {
        foreach (['git', 'release'] as $type) {
            foreach (['noscripts', 'noetc', 'noupdate'] as $tree) {
                $r = $this->runFetchBlock(['FIXTURE_TYPE' => $type, 'FIXTURE_TREE' => $tree]);
                $this->assertSame(1, $r['rc'], $type.'/'.$tree.': '.$r['output']);
                $this->assertStringContainsString('Fetched snapshot is missing', $r['output']);
                $this->assertStringNotContainsString('rsync', $r['calls'], $type.'/'.$tree.': a broken snapshot is never copied into /');
                $this->assertStringNotContainsString('REACHED', $r['output']);
            }
            $r = $this->runFetchBlock(['FIXTURE_TYPE' => $type, 'FIXTURE_TREE' => 'good']);
            $this->assertSame(0, $r['rc'], $r['output']);
            $this->assertSame('rsync -a --ignore-missing-args PMSS/var PMSS/scripts PMSS/etc /', (string) strstr($r['calls'], 'rsync'));
        }
    }

    public function testCriticalSnapshotCommandsUseRequiredRunner(): void
    {
        // Each fetch command, failing alone with its own status, stops the installer with that status before staging.
        foreach ([['git', 'git clone', 41], ['release', 'wget', 42], ['release', 'tar', 43], ['git', 'rsync', 44], ['release', 'rsync', 44]] as [$type, $command, $rc]) {
            $r = $this->runFetchBlock(['FIXTURE_TYPE' => $type, 'FIXTURE_FAIL' => $command]);
            $this->assertSame($rc, $r['rc'], $type.' '.$command.': '.$r['output']);
            $this->assertStringNotContainsString('REACHED', $r['output']);
            $this->assertStringContainsString('Required command failed (rc='.$rc.')', $r['output']);
            if ($command !== 'rsync') {
                $this->assertStringNotContainsString('rsync', $r['calls'], $command.' failed: nothing is staged');
            }
        }
    }

    public function testLatestReleaseResolutionCannotFallThroughEmpty(): void
    {
        $r = $this->runFetchBlock(['FIXTURE_TYPE' => 'release', 'FIXTURE_TAG' => '']);
        $this->assertSame(1, $r['rc'], $r['output']);
        $this->assertStringContainsString('Unable to resolve latest PMSS release tag', $r['output']);
        $this->assertSame('', $r['calls'], 'No tarball is requested without a release tag');
        $r = $this->runFetchBlock(['FIXTURE_TYPE' => 'release', 'FIXTURE_TAG' => 'v9.9.9']);
        $this->assertSame(0, $r['rc'], $r['output']);
        $this->assertStringContainsString('wget https://api.github.com/repos/MagnaCapax/PMSS/tarball/v9.9.9 -O PMSS.tar.gz', $r['calls']);
    }

    /** Run install.sh's fetch block with git, wget, tar and rsync replaced by recorders that fail on request. */
    private function runFetchBlock(array $env): array
    {
        $start = strpos($this->script, 'log_step "Setting up base software"');
        $end = strpos($this->script, "\nmkdir -p /etc/seedbox/config/");
        $this->assertTrue($start !== false && $end !== false, 'Installer fetch block boundary missing');
        $root = $this->pmssMakeTempDir('pmss-install-fetch-');
        $probe = <<<'BASH'
log_step() { :; }
log_info() { :; }
log_error() { printf 'ERR %s\n' "$*"; }
DRY_RUN=false
cd() { :; }
cleanup_snapshot_workspace() { :; }
parse_version_string() { type="$FIXTURE_TYPE"; url=; repository=https://example.invalid/pmss.git; branch=main; }
SOURCE_SPEC=fixture
tree() {
    mkdir -p "$1/etc" "$1/var" "$1/scripts"
    case "$FIXTURE_TREE" in
    noscripts) rmdir "$1/scripts" ;;
    noetc) rmdir "$1/etc" ;;
    noupdate) ;;
    *) : >"$1/scripts/update.php" ;;
    esac
}
fail_on() { [ "$FIXTURE_FAIL" != "$1" ] || return "$2"; }
git() { echo "git $*" >>"$CALLS"; fail_on "git $1" 41 || return $?; [ "$1" != clone ] || tree "$3"; }
wget() {
    if [ "$1" = -qO- ]; then [ -z "$FIXTURE_TAG" ] || printf '{"tag_name": "%s"}\n' "$FIXTURE_TAG"; return 0; fi
    echo "wget $*" >>"$CALLS"; fail_on wget 42 || return $?; : >PMSS.tar.gz
}
tar() { echo "tar $*" >>"$CALLS"; fail_on tar 43 || return $?; tree PMSS; }
rsync() { echo "rsync $*" >>"$CALLS"; fail_on rsync 44; }

BASH;
        $this->pmssWriteFile($root.'/run.sh', $probe.$this->pmssExtractShellFunctions($this->script, ['run_cmd', 'run_required', 'validate_snapshot_tree'])
            ."\n".substr($this->script, $start, $end - $start)."\necho \"REACHED \$VERSION\"\n");
        $env += ['FIXTURE_TREE' => 'good', 'FIXTURE_TAG' => 'v9.9.9', 'FIXTURE_FAIL' => ''];
        $result = $this->pmssExecShellCommand('cd '.escapeshellarg($root).' && '.$this->pmssBuildCommandEnvironmentPrefix($env + ['HOME' => $root, 'CALLS' => $root.'/calls']).'bash run.sh');
        $result['calls'] = is_file($root.'/calls') ? trim((string) file_get_contents($root.'/calls')) : '';
        return $result;
    }


    public function testBootstrapIntentIsPassedToUpdateStep2(): void
    {
        // The command that runs update.php must already see what export_update_bootstrap_env exported.
        $probe = "RUN_UPDATE=true; UPDATE_ARGS=(release)\nlog_step() { :; }\nlog_info() { :; }\nlog_error() { :; }\n"
            ."export_update_bootstrap_env() { export PMSS_FIXTURE_INTENT=handed-over; }\n"
            ."run_cmd() { if [ \"\$1\" = /scripts/update.php ]; then printf 'update sees %s\\n' \"\${PMSS_FIXTURE_INTENT-nothing}\"; fi; return 0; }\n"
            .$this->finalHandoffBlock();
        $result = $this->pmssExecArgvCommand(['bash', '-c', $probe]);
        $this->assertSame(0, $result['rc'], $result['output']);
        $this->assertSame('update sees handed-over', $result['lines'][0] ?? '');
    }

    /** The last block of install.sh: the hand-off to update.php and the root helpers. */
    private function finalHandoffBlock(): string
    {
        $start = strrpos($this->script, "\n".'if [ "$RUN_UPDATE" = true ]; then');
        $this->assertTrue($start !== false, 'Fresh-install hand-off boundary missing');
        return substr($this->script, $start);
    }

    public function testNonInteractivePreservesBootstrapConfiguration(): void
    {
        // Execute only argument parsing, editor selection and environment export, never provisioning.
        $flagsStart = strpos($this->script, '# Installer runtime flags,');
        $flagsEnd = strpos($this->script, "\nexisting_install=false");
        $editorStart = strpos($this->script, "\nrun_editor() {");
        $editorEnd = strpos($this->script, "\nparse_version_string() {");
        foreach ([$flagsStart, $flagsEnd, $editorStart, $editorEnd] as $offset) {
            $this->assertTrue($offset !== false, 'Installer probe boundary missing');
        }
        $probe = 'FORCE_NONINTERACTIVE=false; SCRIPTS_ONLY=false'."\n"
            .'log_info() { :; }; log_warn() { :; }; nano() { echo editor-opened; }'."\n"
            // Stale inherited intent must not disable default quota convergence.
            .'export PMSS_HOSTNAME=stale PMSS_SKIP_HOSTNAME=1 PMSS_QUOTA_MOUNT=/stale PMSS_SKIP_QUOTA=1'."\n"
            .substr($this->script, $flagsStart, $flagsEnd - $flagsStart)
            .substr($this->script, $editorStart, $editorEnd - $editorStart)
            ."\nexport_update_bootstrap_env\n"
            .'printf "hostname=%s skip-hostname=%s quota=%s skip-quota=%s\n" '
            .'"${PMSS_HOSTNAME-unset}" "${PMSS_SKIP_HOSTNAME-unset}" '
            .'"${PMSS_QUOTA_MOUNT-unset}" "${PMSS_SKIP_QUOTA-unset}"'."\n"
            .'run_editor /fixture; printf "editor-rc=%s\n" "$?"';

        foreach ([
            [[], 'unset', 'unset', 'unset', 'unset'],
            [['--hostname=fixture.example.invalid', '--quota-mount=/home'], 'fixture.example.invalid', 'unset', '/home', 'unset'],
            [['--hostname', 'fixture.example.invalid', '--quota-mount', '/home'], 'fixture.example.invalid', 'unset', '/home', 'unset'],
            [['--skip-hostname', '--skip-quota'], 'unset', '1', 'unset', '1'],
            [['--skip-hostname', '--hostname=fixture.example.invalid', '--skip-quota', '--quota-mount=/home'], 'fixture.example.invalid', 'unset', '/home', 'unset'],
            [['--hostname=fixture.example.invalid', '--skip-hostname', '--quota-mount=/home', '--skip-quota'], 'fixture.example.invalid', 'unset', '/home', 'unset'],
            [['--hostname=fixture.example.invalid', '--skip-quota'], 'fixture.example.invalid', 'unset', 'unset', '1'],
            [['--skip-hostname', '--quota-mount=/home'], 'unset', '1', '/home', 'unset'],
        ] as $case) {
            // Non-interactive must work before or after the other options.
            foreach ([array_merge(['--non-interactive'], $case[0]), array_merge($case[0], ['--non-interactive'])] as $arguments) {
                $result = $this->pmssExecArgvCommand(array_merge(['bash', '-c', $probe, '--'], $arguments));
                $this->assertSame(0, $result['rc'], $result['output']);
                $this->assertSame(sprintf(
                    "hostname=%s skip-hostname=%s quota=%s skip-quota=%s\neditor-rc=0",
                    $case[1], $case[2], $case[3], $case[4]
                ), $result['output'], implode(' ', $arguments));
            }
        }
    }

    public function testFreshInstallHandoffExitStatusAndHelperExecution(): void
    {
        // Run only the final hand-off block, with every system command replaced by a recorder.
        $probe = <<<'BASH'
fixture_rc="$1"; RUN_UPDATE="$2"; UPDATE_ARGS=(release)
log_step() { :; }
log_info() { :; }
log_error() { printf '%s\n' "$*"; }
export_update_bootstrap_env() { :; }
run_cmd() {
    printf 'command:%s\n' "$1"
    if [ "$1" = /scripts/update.php ]; then return "$fixture_rc"; fi
    return 0
}
BASH;
        $probe .= $this->finalHandoffBlock();
        $update = 'command:/scripts/update.php';
        $success = $update."\n".implode("\n", [
            'command:/scripts/util/setupRootCron.php',
            'command:/scripts/util/setupPermissions.php',
            'command:/scripts/util/quotaFix.php',
            'command:/scripts/util/ftpConfig.php',
        ]);
        foreach ([[0, 'true'], [1, 'true'], [42, 'true'], [127, 'true'], [255, 'true'], [42, 'false']] as $case) {
            $result = $this->pmssExecArgvCommand(['bash', '-c', $probe, '--', (string) $case[0], $case[1]]);
            $expectedRc = $case[1] === 'true' ? $case[0] : 0;
            $expected = $case[1] === 'false' ? '' : ($expectedRc === 0 ? $success : $update."\n"
                .'Update failed (rc='.$expectedRc.'); see /var/log/pmss/update.log');
            $this->pmssAssertArraySubsetSame(['rc' => $expectedRc, 'output' => $expected], $result, $result['output']);
        }
    }

    public function testHomeMountPreflightPrecedesProvisioning(): void
    {
        // Dry run of install.sh from its first line up to the first provisioning step (the apt source rewrites).
        $end = strpos($this->script, "\nlog_info \"Installer bootstrap: leaving existing apt sources untouched");
        $this->assertTrue($end !== false, 'Installer provisioning boundary missing');
        $installer = str_replace(['LOG_FILE="/var/log/pmss-install.log"', 'if pmssDetectExistingInstall; then'], ['LOG_FILE=', 'if false; then'], substr($this->script, 0, $end), $count);
        $this->assertSame(2, $count, 'Host-state seams of the installer probe');
        $root = $this->pmssMakeTempDir('pmss-install-preflight-');
        $stubs = "mountpoint() { return \"\$FIXTURE_MOUNT_RC\"; }\nwget() { return 0; }\n"
            ."df() { printf 'Filesystem 1024-blocks Used Available Capacity Mounted\\n/dev/x 1 1 95131836 1%% /\\n'; }\n";
        $this->pmssWriteFile($root.'/run.sh', $stubs.$installer."\n");
        $run = function (int $mountRc, string $override) use ($root): array {
            return $this->pmssExecShellCommand('bash '.escapeshellarg($root.'/run.sh').' --dry-run --non-interactive', [
                'FIXTURE_MOUNT_RC' => (string) $mountRc, 'PMSS_SKIP_HOME_MOUNT_CHECK' => $override,
            ]);
        };
        $r = $run(1, '');
        $this->assertSame(1, $r['rc'], $r['output']);
        $this->assertStringContainsString('/home is not mounted as a separate filesystem', $r['output']);
        $this->assertStringNotContainsString('Install summary', $r['output'], 'Nothing is planned before the check passes');
        foreach ([[0, ''], [1, '1'], [1, 'true'], [1, 'TRUE']] as [$mountRc, $override]) {
            $r = $run($mountRc, $override);
            $this->assertSame(0, $r['rc'], 'mount rc '.$mountRc.', override "'.$override.'": '.$r['output']);
            $this->assertStringContainsString('Install summary', $r['output']);
        }
        foreach (['0', 'no', 'false'] as $override) {
            $this->assertSame(1, $run(1, $override)['rc'], 'Only 1 or true skips the /home check, not "'.$override.'"');
        }
        // An existing install already has its /home; the check does not stop an update.
        $function = $this->pmssExtractShellFunction($this->script, 'preflight_checks');
        $existing = $this->pmssExecArgvCommand(['bash', '-c', $stubs."log_error() { echo ERR; }\nlog_warn() { :; }\nexisting_install=true\nFIXTURE_MOUNT_RC=1\n".$function."\npreflight_checks; echo rc=\$?"]);
        $this->assertSame('rc=0', $existing['output']);
    }


    public function testBullseyeSecurityRewriteTouchesOnlyBullseyeSecurityLines(): void
    {
        $root = $this->pmssMakeTempDir('pmss-install-bullseye-');
        $original = implode("\n", [
            'deb http://deb.debian.org/debian bullseye main',
            'deb http://security.debian.org/debian-security bullseye-security main',
            'deb-src http://security.debian.org/debian-security/ bullseye-security main contrib',
            'deb [arch=amd64] https://deb.debian.org/debian-security bullseye-security main',
            '# deb http://security.debian.org/debian-security bullseye-security main',
            'deb http://deb.debian.org/debian bullseye-updates main',
        ])."\n";
        $this->pmssWriteFiles($root, [
            'apt/sources.list' => $original,
            'apt/sources.list.d/extra.list' => "deb http://security.debian.org/debian-security bullseye-security main\n",
            'target.list' => "deb http://security.debian.org/debian-security bullseye-security main\n",
            'bookworm' => "VERSION_CODENAME=bookworm\n",
            'bullseye' => "PRETTY_NAME=\"Debian GNU/Linux 11 (bullseye)\"\nVERSION_CODENAME=\"bullseye\"\n",
        ]);
        symlink($root.'/target.list', $root.'/apt/sources.list.d/link.list');

        $script = $this->pmssWriteFile($root.'/run.sh', "log_info() { echo \"INFO \$*\"; }\nlog_warn() { echo \"WARN \$*\"; }\n"
            .$this->pmssExtractShellFunction($this->script, 'bootstrap_bullseye_security_archive')."\n"
            .'bootstrap_bullseye_security_archive "$1" "$2"'."\n");

        $run = function (string $release) use ($script, $root): array {
            return $this->pmssExecShellCommand('bash '.escapeshellarg($script).' '.escapeshellarg($root.'/'.$release).' '.escapeshellarg($root.'/apt'));
        };

        $result = $run('bookworm');
        $this->assertSame(0, $result['rc']);
        $this->assertSame($original, file_get_contents($root.'/apt/sources.list'), 'Other releases stay untouched');

        $result = $run('bullseye');
        $this->assertSame(0, $result['rc'], $result['output']);
        $this->assertSame(implode("\n", [
            'deb http://deb.debian.org/debian bullseye main',
            'deb http://archive.debian.org/debian-security bullseye-security main',
            'deb-src http://archive.debian.org/debian-security bullseye-security main contrib',
            'deb [arch=amd64] http://archive.debian.org/debian-security bullseye-security main',
            '# deb http://security.debian.org/debian-security bullseye-security main',
            'deb http://deb.debian.org/debian bullseye-updates main',
        ])."\n", file_get_contents($root.'/apt/sources.list'));
        $this->assertSame($original, file_get_contents($root.'/apt/sources.list.pmss-bootstrap.save'), 'Backup keeps the original');
        $this->assertSame("deb http://archive.debian.org/debian-security bullseye-security main\n", file_get_contents($root.'/apt/sources.list.d/extra.list'));
        $this->assertStringContainsString('security.debian.org', (string) file_get_contents($root.'/target.list'), 'Symlinked lists are not followed');
        $this->assertStringContainsString('WARN Debian 11: '.$root.'/apt/sources.list.d/link.list is a symlink', $result['output']);

        $second = $run('bullseye');
        $this->assertSame(0, $second['rc']);
        $this->assertStringNotContainsString('INFO', $second['output'], 'A second run changes nothing');
        $this->assertSame($original, file_get_contents($root.'/apt/sources.list.pmss-bootstrap.save'), 'Backup is not overwritten');
    }

    public function testBusterRewriteMovesOnlyBusterDebianLinesToTheArchive(): void
    {
        $root = $this->pmssMakeTempDir('pmss-install-buster-');
        $original = implode("\n", [
            'deb http://deb.debian.org/debian buster main',
            'deb-src http://deb.debian.org/debian/ buster main contrib',
            'deb http://ftp.fi.debian.org/debian buster-updates main',
            'deb http://security.debian.org/debian-security buster/updates main',
            'deb [arch=amd64] https://deb.debian.org/debian buster-backports main',
            '# deb http://deb.debian.org/debian buster main',
            'deb https://mediaarea.net/repo/deb/debian buster main',
            'deb http://deb.debian.org/debian bullseye main',
        ])."\n";
        $this->pmssWriteFiles($root, [
            'apt/sources.list' => $original,
            'target.list' => "deb http://deb.debian.org/debian buster main\n",
            'bookworm' => "VERSION_CODENAME=bookworm\n",
            'buster' => "PRETTY_NAME=\"Debian GNU/Linux 10 (buster)\"\nVERSION_CODENAME=buster\n",
        ]);
        $this->pmssEnsureDir($root.'/apt/sources.list.d');
        symlink($root.'/target.list', $root.'/apt/sources.list.d/link.list');

        $script = $this->pmssWriteFile($root.'/run.sh', "log_info() { echo \"INFO \$*\"; }\nlog_warn() { echo \"WARN \$*\"; }\n"
            .$this->pmssExtractShellFunction($this->script, 'bootstrap_buster_archive')."\n"
            .'bootstrap_buster_archive "$1" "$2"'."\n");

        $run = function (string $release) use ($script, $root): array {
            return $this->pmssExecShellCommand('bash '.escapeshellarg($script).' '.escapeshellarg($root.'/'.$release).' '.escapeshellarg($root.'/apt'));
        };

        $result = $run('bookworm');
        $this->assertSame(0, $result['rc']);
        $this->assertSame($original, file_get_contents($root.'/apt/sources.list'), 'Other releases stay untouched');

        $result = $run('buster');
        $this->assertSame(0, $result['rc'], $result['output']);
        $this->assertSame(implode("\n", [
            'deb http://archive.debian.org/debian buster main',
            'deb-src http://archive.debian.org/debian buster main contrib',
            'deb http://archive.debian.org/debian buster-updates main',
            'deb http://archive.debian.org/debian-security buster/updates main',
            'deb [arch=amd64] http://archive.debian.org/debian buster-backports main',
            '# deb http://deb.debian.org/debian buster main',
            'deb https://mediaarea.net/repo/deb/debian buster main',
            'deb http://deb.debian.org/debian bullseye main',
        ])."\n", file_get_contents($root.'/apt/sources.list'));
        $this->assertSame($original, file_get_contents($root.'/apt/sources.list.pmss-bootstrap.save'), 'Backup keeps the original');
        $this->assertStringContainsString('deb.debian.org', (string) file_get_contents($root.'/target.list'), 'Symlinked lists are not followed');
        $this->assertStringContainsString('WARN Debian 10: '.$root.'/apt/sources.list.d/link.list is a symlink', $result['output']);

        $second = $run('buster');
        $this->assertSame(0, $second['rc']);
        $this->assertStringNotContainsString('INFO', $second['output'], 'A second run changes nothing');
    }
    public function testFreeSpaceGuardComparesIntegerKibOnLargeAndSmallDisks(): void
    {
        $this->assertSame(1, preg_match('/^\tfree_kib=.*?\n\tfi\n/ms', $this->script, $m), 'Guard block found');
        $root = $this->pmssMakeTempDir('pmss-install-freespace-');
        $script = $this->pmssWriteFile($root.'/run.sh', "log_error() { echo \"ERROR \$*\"; }\n"
            ."df() { printf 'Filesystem 1024-blocks Used Available Capacity Mounted\\n/dev/x 1 1 %s 1%% /\\n' \"\$FAKE_KIB\"; }\n"
            ."required_kib=\$((2 * 1024 * 1024))\n".$m[0]."echo PASSED\n");
        foreach (['95131836' => 0, '1048576' => 1] as $kib => $rc) {
            $r = $this->pmssExecShellCommand('FAKE_KIB='.$kib.' bash '.escapeshellarg($script));
            $this->assertSame($rc, $r['rc'], $kib.' KiB: '.$r['output']);
            $this->assertStringNotContainsString('integer expression', $r['output']);
        }
    }
}
