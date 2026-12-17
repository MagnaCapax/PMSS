<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/**
 * fetchSnapshot() must fall back to the codeload branch tarball when `git clone`
 * fails (e.g. a network/edge that blocks the git-upload-pack POST with HTTP 401
 * while plain HTTPS GETs still succeed). codeload is a separate CDN, not the
 * git-upload-pack endpoint. See docs/adr/0050.
 */
class UpdateCodeloadFallbackTest extends TestCase
{
    public function testDatedPinsResolveRealHistoryOrFailBeforeStaging(): void
    {
        $root = $this->pmssMakeTempDir('pmss-dated-pin-');
        $repo = $this->pmssEnsureDir($root.'/source', 0777);
        // Disable inherited config/hooks and use only local file transport.
        $environment = [
            'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_ALLOW_PROTOCOL' => 'file', 'TZ' => 'UTC',
        ];
        $this->pmssWithEnv($environment, function () use ($root, $repo): void {
            $git = 'git -C '.escapeshellarg($repo).' ';
            $this->assertSame(0, $this->pmssExecShellCommand($git.'init --quiet')['rc']);
            $this->assertSame(0, $this->pmssExecShellCommand($git.'symbolic-ref HEAD refs/heads/main')['rc']);
            $commits = [];
            foreach (['2020-01-01 12:00:00', '2020-01-03 12:00:00', '2020-01-05 12:00:00'] as $date) {
                $result = $this->pmssExecShellCommand(
                    $git.'-c user.name=Fixture -c user.email=fixture@example.invalid'
                    .' -c commit.gpgsign=false commit --quiet --allow-empty -m fixture',
                    ['GIT_AUTHOR_DATE' => $date.' +0000', 'GIT_COMMITTER_DATE' => $date.' +0000']
                );
                $this->assertSame(0, $result['rc'], $result['output']);
                $commits[] = trim($this->pmssRunShellCommand($git.'rev-parse HEAD'));
            }

            // Load the real bootstrap with logs redirected inside the fixture.
            $source = preg_replace('/^#![^\n]*\n/', '', $this->pmssReadRepoFile('scripts/update.php'));
            $source = str_replace("const JSON_LOG              = '/var/log/pmss-update.jsonl';",
                'const JSON_LOG = '.var_export($root.'/events.jsonl', true).';', $source);
            $this->pmssWriteFile($root.'/bootstrap.php', $source);
            $php = $this->pmssBuildInlinePhpCommand('function logmsg(string $message): void { echo $message."\\n"; }'
                .' require '.var_export($root.'/bootstrap.php', true).';'
                .' $spec = ["type" => "git", "repo" => $argv[1], "branch" => "main", "pin" => $argv[2]];'
                .' echo "FETCHED=".fetchSnapshot($spec, $argv[3]);');
            $cases = [
                ['file://'.$repo, '2020-01-02', $commits[0]],
                ['file://'.$repo, '2020-01-04', $commits[1]],
                ['file://'.$repo, '2020-01-03', $commits[0]],
                ['file://'.$repo, '2020-01-03 12:00', $commits[1]],
                ['file://'.$repo, '2020-01-06', $commits[2]],
                ['file://'.$repo, '2019-12-31', null],
                [$repo, '2020-01-04', $commits[1]],
                ['file://'.$repo, '', $commits[2]],
            ];
            // A shallow source must not produce an apparently successful pin.
            $shallow = $root.'/shallow';
            $result = $this->pmssExecShellCommand('git clone --quiet --depth=1 '
                .escapeshellarg('file://'.$repo).' '.escapeshellarg($shallow));
            $this->assertSame(0, $result['rc'], $result['output']);
            $cases[] = ['file://'.$shallow, '2020-01-06', null];
            foreach ($cases as $index => [$remote, $pin, $expected]) {
                $clone = $root.'/clone '.$index;
                $result = $this->pmssExecShellCommand($php.' '.escapeshellarg($remote)
                    .' '.escapeshellarg($pin).' '.escapeshellarg($clone));
                $this->assertSame($expected === null ? 12 : 0, $result['rc'], $result['output']);
                if ($expected === null) {
                    $this->pmssAssertStringNotContainsString('FETCHED=', $result['output']);
                    $this->assertStringContainsString($index === 5 ? 'No git commit' : 'incomplete git history', $result['output']);
                    continue;
                }
                $actual = trim($this->pmssRunShellCommand('git -C '.escapeshellarg($clone).' rev-parse HEAD'));
                $this->assertSame($expected, $actual, $result['output']);
                $this->assertSame($pin === '', is_file($clone.'/.git/shallow'));
                if ($pin !== '') {
                    $this->assertStringContainsString('--detach '.$expected, str_replace("'", '', $result['output']));
                }
            }
        });
    }

    /**
     * Run fetchSnapshot() from the real updater with git and curl replaced by recorders, so nothing touches a network.
     * With $cloneFails the clone exits 128; otherwise it leaves a shallow clone. The archive fetch copies a local tarball.
     *
     * @return array{rc:int,output:string,log:string,dest:string}
     */
    private function fetchSnapshotWithStubs(string $pin, bool $cloneFails): array
    {
        $root = $this->pmssMakeTempDir('pmss-codeload-');
        $bin = $root.'/bin';
        $log = $root.'/commands.log';
        $dest = $root.'/dest';
        $this->pmssWriteFile($root.'/release/repo-main/scripts/fixture-marker', 'marker');
        $this->pmssEnsureDir($dest);
        $this->pmssCreateTarGzArchive($root.'/branch.tgz', $root.'/release', ['repo-main']);
        $this->pmssWriteExecutableFile($bin.'/git', <<<'SH'
#!/bin/sh
echo "git $*" >> "$FIXTURE_LOG"
case " $* " in
*" clone "*)
    [ "$FIXTURE_CLONE_FAILS" = 1 ] && exit 128
    for last; do :; done
    mkdir -p "$last/.git" && touch "$last/.git/shallow"
    exit 0 ;;
*" fetch "*) rm -f "$2/.git/shallow"; exit 0 ;;
*" rev-list "*) echo aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa; exit 0 ;;
esac
exit 0

SH);
        $this->pmssWriteExecutableFile($bin.'/curl', <<<'SH'
#!/bin/sh
echo "curl $*" >> "$FIXTURE_LOG"
while [ $# -gt 0 ]; do [ "$1" = -o ] && out="$2"; shift; done
cp "$FIXTURE_TARBALL" "$out"

SH);
        $source = preg_replace('/^#![^\n]*\n/', '', $this->pmssReadRepoFile('scripts/update.php'));
        $source = str_replace("const JSON_LOG              = '/var/log/pmss-update.jsonl';", 'const JSON_LOG = '.var_export($root.'/events.jsonl', true).';', $source, $replaced);
        $this->assertSame(1, $replaced, 'The updater log path is redirected into the fixture');
        $this->pmssWriteFile($root.'/bootstrap.php', $source);
        $php = $this->pmssBuildInlinePhpCommand('function logmsg(string $message): void { echo $message."\\n"; }'
            .' require '.var_export($root.'/bootstrap.php', true).';'
            .' echo "FETCHED=".fetchSnapshot(["type" => "git", "repo" => "https://github.com/example/pmss.git", "branch" => "main", "pin" => '.var_export($pin, true).'], '.var_export($dest, true).');');
        $result = $this->pmssExecShellCommand($php, ['PATH' => $bin.':'.getenv('PATH'), 'FIXTURE_LOG' => $log, 'FIXTURE_TARBALL' => $root.'/branch.tgz',
            'FIXTURE_CLONE_FAILS' => $cloneFails ? '1' : '0']);
        return ['rc' => $result['rc'], 'output' => $result['output'], 'log' => is_file($log) ? (string) file_get_contents($log) : '', 'dest' => $dest];
    }

    public function testGitCloneFailureFallsBackToCodeloadBranchTarball(): void
    {
        $run = $this->fetchSnapshotWithStubs('', true);
        $this->assertSame(0, $run['rc'], $run['output']);
        $this->assertStringContainsString('falling back to codeload branch tarball', $run['output']);
        $this->assertStringContainsString('curl -sfL --http1.1 ', $run['log']);
        $this->assertStringContainsString('https://codeload.github.com/example/pmss/tar.gz/refs/heads/main', $run['log']);
        $this->assertSame('marker', file_get_contents($run['dest'].'/scripts/fixture-marker'), 'The branch tarball is extracted without its top directory');
    }

    public function testCodeloadFallbackUsesHttp11ForKnownCodeloadHttp2Defect(): void
    {
        $run = $this->fetchSnapshotWithStubs('', true);
        $this->assertSame(1, preg_match('/^curl [^\n]*--http1\.1[^\n]*codeload\.github\.com/m', $run['log']), $run['log']);
    }

    public function testPinnedSpecStaysFatalOnCloneFailureBecauseTarballHasNoHistory(): void
    {
        // A pin needs git history to resolve a commit cutoff and the tarball has none, so a failed clone stays fatal.
        $run = $this->fetchSnapshotWithStubs('2020-01-02', true);
        $this->assertSame(12, $run['rc'], $run['output']);
        $this->assertStringContainsString('a pinned spec requires git history', $run['output']);
        $this->assertStringNotContainsString('curl', $run['log'], 'No tarball is fetched for a pinned spec');
        $this->assertStringNotContainsString('FETCHED=', $run['output']);
    }

    public function testGitCloneAndPinFetchForceHttp11ToAvoidGitHubHttp2Challenge(): void
    {
        $run = $this->fetchSnapshotWithStubs('2020-01-02', false);
        $this->assertSame(0, $run['rc'], $run['output']);
        $this->assertSame(1, preg_match('/^git -c http\.version=HTTP\/1\.1 clone --quiet [^\n]*$/m', $run['log']), $run['log']);
        $this->assertSame(1, preg_match('/^git -C [^\n]* -c http\.version=HTTP\/1\.1 fetch --quiet --unshallow$/m', $run['log']), $run['log']);
    }
}
