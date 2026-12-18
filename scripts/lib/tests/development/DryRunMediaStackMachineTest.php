<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/MiniMachineCaseTrait.php';

/**
 * The media stack installer (etc/skel/install-media-stack.sh) run as an account of a machine, with and without --dry-run. The machine has
 * no network: the downloader answers the four metadata lookups the installer makes (SABnzbd and Autobrr releases, the Jellyfin file index,
 * the .NET release metadata) from files of the machine and says yes to every reachability check. The dry run must reach its end, say what
 * it would do and change nothing in the account's home but its own log, and download nothing; the real run on the same machine starts
 * downloading (its checksum list first). The home is one that has run the installer before. What this case does not cover: a dry run on
 * a home without ~/.bin and the app directories, which stops with an error at its first Servarr app and, where it gets further, creates
 * some of those directories.
 */
class DryRunMediaStackMachineTest extends TestCase
{
    use MiniMachineCaseTrait;

    private function machine(): MiniMachine
    {
        $m = $this->miniMachine();
        $m->standIn('dpkg', 0, 'amd64');
        $m->account('fixtur01', 1001);
        $hash = str_repeat('a', 128);
        $m->put('/srv/answers/sabnzbd', "{\n  \"tag_name\": \"4.5.0\",\n  \"assets\": [\n    {\n      \"browser_download_url\": \"https://github.com/sabnzbd/sabnzbd/releases/download/4.5.0/SABnzbd-4.5.0-src.tar.gz\"\n    }\n  ]\n}\n");
        $m->put('/srv/answers/autobrr', "{\n  \"tag_name\": \"v1.60.0\",\n  \"assets\": [\n    {\n      \"browser_download_url\": \"https://github.com/autobrr/autobrr/releases/download/v1.60.0/autobrr_1.60.0_linux_x86_64.tar.gz\"\n    }\n  ]\n}\n");
        $m->put('/srv/answers/jellyfin', "<html><body><a href=\"jellyfin_10.10.3-amd64.tar.gz\">jellyfin_10.10.3-amd64.tar.gz</a></body></html>\n");
        $m->put('/srv/answers/dotnet', json_encode(['latest-release' => '8.0.11', 'releases' => [['release-version' => '8.0.11', 'aspnetcore-runtime' => ['version' => '8.0.11', 'files' => [
            ['name' => 'aspnetcore-runtime-linux-x64.tar.gz', 'rid' => 'linux-x64', 'hash' => $hash,
                'url' => 'https://builds.dotnet.microsoft.com/dotnet/aspnetcore/Runtime/8.0.11/aspnetcore-runtime-8.0.11-linux-x64.tar.gz']]]]]], JSON_UNESCAPED_SLASHES)."\n");
        // Metadata lookups end in "\n<status>" (curl -w); reachability checks (HEAD, range) print nothing and succeed; downloads to a file fail.
        $m->standInScript('curl', <<<'SH'
url=""; out=""; prev=""
for a in "$@"; do
  case "$a" in http*) url="$a" ;; esac
  [ "$prev" = "-o" ] && out="$a"
  prev="$a"
done
case "$*" in *" -w "*)
  case "$url" in
    *api.github.com/repos/sabnzbd/sabnzbd/releases/latest) cat /srv/answers/sabnzbd ;;
    *api.github.com/repos/autobrr/autobrr/releases/latest) cat /srv/answers/autobrr ;;
    *repo.jellyfin.org/files/server/linux/latest-stable/amd64/) cat /srv/answers/jellyfin ;;
    *release-metadata/8.0/releases.json) cat /srv/answers/dotnet ;;
  esac
  printf '\n200'
  exit 0 ;;
esac
case "$*" in *" -fsIL "*|*" -r 0-0 "*) exit 0 ;; esac
[ -n "$out" ] && [ "$out" != /dev/null ] && exit 22
exit 0
SH
        );
        // A home that has run the installer before: its directories exist (a dry run on a fresh home is a separate case).
        foreach (['.bin/dotnet', '.bin/jellyfin', '.config/sonarr', '.config/radarr', '.config/prowlarr', '.config/sabnzbd', '.config/cloudplow', '.config/autobrr',
            '.config/jellyfin/config', '.config/jellyfin/data', '.config/jellyfin/log'] as $directory) {
            $m->mkdir('/home/fixtur01/'.$directory);
        }
        $m->put('/home/fixtur01/data/keep', "keep\n");
        $m->owner('/home/fixtur01', 1001, 1001, true);
        // The updater reserves each app's port as a root-written marker in the home.
        foreach (['sonarr', 'radarr', 'prowlarr', 'sabnzbd', 'cloudplow', 'autobrr', 'jellyfin'] as $number => $app) {
            $m->put('/home/fixtur01/.media-stack-port-'.$app, (23100 + $number)."\n", 0644);
        }
        return $m;
    }

    /** @return array{rc:int, output:string, calls:array<int, string[]>, changes:string[]} */
    private function installer(MiniMachine $m, string $flag): array
    {
        return $this->asAccount($m, 'fixtur01', ['bash', '/etc/skel/install-media-stack.sh', $flag], 100);
    }

    public function testMediaStackInstallerDryRunReachesItsEndAndChangesNothingButItsLog(): void
    {
        $m = $this->machine();
        $run = $this->installer($m, '--dry-run');
        $this->assertSame(0, $run['rc'], 'exit code: '.$run['output']);
        $this->assertStringContainsString('SABnzbd: 4.5.0', $run['output'], 'the dry run did not resolve the versions: '.$run['output']);
        $this->assertStringContainsString('Jellyfin: jellyfin_10.10.3-amd64.tar.gz', $run['output']);
        $this->assertStringContainsString('[dry-run] would', $run['output'], 'the dry run does not say what it would do');
        $this->assertSame(['added /home/fixtur01/.install-media-stack.log 1001:1001'], $run['changes'], 'what the dry run changed: '.json_encode($run['changes']));
        $this->assertSame("keep\n", $m->read('/home/fixtur01/data/keep'));
        $this->assertSame([], $this->downloads($run['calls']), 'the dry run downloaded something');
        // The same command without the flag starts downloading (its checksum list first); nothing is served in this machine, so it stops early.
        $real = $this->installer($this->machine(), '');
        $this->assertTrue($this->downloads($real['calls']) !== [], 'the real run does not download: '.$real['output']);
    }

    /**
     * The downloader calls that save to a file (curl -o, wget -O).
     *
     * @param array<int, string[]> $calls
     * @return array<int, string[]>
     */
    private function downloads(array $calls): array
    {
        return array_values(array_filter($calls, static function (array $call): bool {
            $toFile = in_array('-O', $call, true) || (in_array('-o', $call, true) && !in_array('/dev/null', $call, true));
            return $toFile;
        }));
    }

}
