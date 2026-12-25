<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/MiniMachineCaseTrait.php';

/**
 * The media stack installer (etc/skel/install-media-stack.sh) run as an account of a machine, with and without --dry-run. The machine has
 * no network: the downloader answers the four metadata lookups the installer makes (SABnzbd and Autobrr releases, the Jellyfin file index,
 * the .NET release metadata) from files of the machine and says yes to every reachability check. The dry run must reach its end, say what
 * it would do and change nothing in the account's home but its own log, and download nothing; the real run on the same machine starts
 * downloading (its checksum list first). The main case uses a home that has run the installer before (its directories exist); the fresh
 * case uses a new account's home, with what etc/skel gives it and none of the installer's directories, listed before and after the
 * dry run; one more case keeps a shell file of the customer's that the installer's own file steps could touch.
 */
class DryRunMediaStackMachineTest extends TestCase
{
    use MiniMachineCaseTrait;

    /** A machine with an account and the answers of the installer's metadata lookups; $freshHome gives the account a new account's home. */
    private function machine(bool $freshHome = false): MiniMachine
    {
        $m = $this->miniMachine();
        $m->standIn('dpkg', 0, 'amd64');
        // Without an ffmpeg the installer skips Jellyfin; the host may not have one.
        $m->standIn('ffmpeg', 0, 'ffmpeg version 6.1.1');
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
        if ($freshHome) {
            // A new account: what etc/skel gives it, and neither ~/.bin nor any app directory.
            foreach (['.bashrc', '.profile', '.config/docker/daemon.json', '.config/systemd/user/.gitkeep', '.lighttpd/php.ini', 'data/.gitkeep'] as $name) {
                $m->put('/home/fixtur01/'.$name, (string) file_get_contents(dirname(__DIR__, 4).'/etc/skel/'.$name));
            }
        } else {
            // A home that has run the installer before: its directories exist.
            foreach (['.bin/dotnet', '.bin/jellyfin', '.config/sonarr', '.config/radarr', '.config/prowlarr', '.config/sabnzbd', '.config/cloudplow', '.config/autobrr',
                '.config/jellyfin/config', '.config/jellyfin/data', '.config/jellyfin/log'] as $directory) {
                $m->mkdir('/home/fixtur01/'.$directory);
            }
            $m->put('/home/fixtur01/data/keep', "keep\n");
        }
        $m->owner('/home/fixtur01', 1001, 1001, true);
        // The updater reserves each app's port as a root-written marker in the home.
        foreach (['sonarr', 'radarr', 'prowlarr', 'sabnzbd', 'cloudplow', 'autobrr', 'jellyfin'] as $number => $app) {
            $m->put('/home/fixtur01/.media-stack-port-'.$app, (23100 + $number)."\n", 0644);
        }
        return $m;
    }

    /** @return array{rc:int, output:string, calls:array<int, string[]>, changes:string[]} */
    private function installer(MiniMachine $m, string ...$flags): array
    {
        // A customer runs it from the home directory, so a path the installer takes relative to its working directory lands in the home.
        return $this->asAccount($m, 'fixtur01', array_merge(['sh', '-c', 'cd "$HOME" && exec bash /etc/skel/install-media-stack.sh "$@"', 'installer'], $flags), 100);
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

    public function testMediaStackInstallerDryRunOnAFreshHomeReachesItsEndAndLeavesTheHomeAsItWas(): void
    {
        $m = $this->machine(true);
        // The ffmpeg option makes the Jellyfin steps run whatever the host has installed, and a processor without SSE4.1 makes the installer
        // plan the staging of its replacement SQLite library, a step that makes a directory in the home when it is not a dry run.
        $m->procFile('/proc/cpuinfo', "processor\t: 0\nflags\t\t: fpu vme \n");
        $flags = ['--dry-run', '--jellyfin-ffmpeg=/opt/ffmpeg/ffmpeg'];
        $before = $this->homeListing($m);
        $this->assertSame([], array_values(array_filter($before, static function (string $line): bool {
            return preg_match('/^(\.bin|\.config\/(sonarr|radarr|prowlarr|sabnzbd|cloudplow|autobrr|jellyfin)|jellyfin|dotnet)( |\/)/', $line) === 1;
        })), 'the home is not a fresh one: '.json_encode($before));
        $run = $this->installer($m, ...$flags);
        // A directory that is not there yet is not entered, so the run does not stop after "Downloading...RADARR".
        $this->assertSame(0, $run['rc'], 'exit code: '.$run['output']);
        foreach (['Downloading...RADARR', 'Downloading...PROWLARR', 'Downloading...SONARR', '[dry-run] would install Autobrr', 'Downloading...ASPNETCORE', 'Downloading...JELLYFIN'] as $step) {
            $this->assertStringContainsString($step, $run['output'], 'the dry run did not reach: '.$step);
        }
        $this->assertStringContainsString('[dry-run] would restart lighttpd/php-cgi', $run['output'], 'the dry run did not reach its end: '.$run['output']);
        // What it would make is printed instead of made.
        $this->assertStringContainsString('[dry-run] would stage pinned SQLitePCLRaw', $run['output']);
        $this->assertStringContainsString('[dry-run] would create ~/.bin', $run['output']);
        $this->assertStringContainsString('[dry-run] would create /home/fixtur01/.bin/dotnet', $run['output']);
        $this->assertSame($before, $this->homeListing($m), 'the dry run changed the home: '.json_encode($run['changes']));
        $this->assertSame(['added /home/fixtur01/.install-media-stack.log 1001:1001'], $run['changes'], 'what the dry run changed: '.json_encode($run['changes']));
        $this->assertSame([], $this->downloads($run['calls']), 'the dry run downloaded something');
        // The same flags without the dry run make the directories: the listing above differs because of the flag, not because the run was empty.
        $realMachine = $this->machine(true);
        $realMachine->procFile('/proc/cpuinfo', "processor\t: 0\nflags\t\t: fpu vme sse4_1 avx \n");
        $real = $this->installer($realMachine, '--jellyfin-ffmpeg=/opt/ffmpeg/ffmpeg');
        $this->assertTrue(in_array('added /home/fixtur01/.bin/ 1001:1001', $real['changes'], true), 'the real run does not make ~/.bin: '.json_encode($real['changes']).' '.$real['output']);
    }

    public function testMediaStackInstallerDryRunLeavesTheCustomersShellFileAsItIs(): void
    {
        $m = $this->machine();
        $custom = "# my own\nalias ll='ls -l'\n";
        $m->put('/home/fixtur01/.bashrc.custom', $custom, 0644);
        $m->owner('/home/fixtur01/.bashrc.custom', 1001, 1001);
        $run = $this->installer($m, '--dry-run');
        $this->assertSame(0, $run['rc'], 'exit code: '.$run['output']);
        $this->assertSame($custom, $m->read('/home/fixtur01/.bashrc.custom'));
        $this->assertSame(['added /home/fixtur01/.install-media-stack.log 1001:1001'], $run['changes'], 'what the dry run changed: '.json_encode($run['changes']));
    }

    /**
     * Every path of the account's home with its type, mode and owner, sorted, without the installer's own log.
     *
     * @return string[]
     */
    private function homeListing(MiniMachine $m): array
    {
        $run = $m->run(['find', '/home/fixtur01', '-mindepth', '1', '-printf', '%P %y %m %U:%G\n']);
        $this->assertSame(0, $run['rc'], 'listing the home: '.$run['output']);
        $lines = array_values(array_filter(explode("\n", $run['output']), static function (string $line): bool {
            return $line !== '' && strpos($line, '.install-media-stack.log ') !== 0;
        }));
        sort($lines, SORT_STRING);
        return $lines;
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
