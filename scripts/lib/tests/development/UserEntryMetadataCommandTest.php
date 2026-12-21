<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once dirname(__DIR__, 2).'/update/runtime/commands.php';

final class UserEntryMetadataCommandTest extends LibraryFixtureTestCase
{
    public function testModeWalkSkipsLinkedEntriesAndKeepsOrdinaryFiles(): void
    {
        $root = $this->pmssMakeTempDir('pmss-entry-mode-');
        $tree = $this->pmssEnsureDir($root.'/tree');
        $regular = $this->pmssWriteFile($tree.'/regular', 'data');
        $linked = $this->pmssWriteFile($tree.'/linked', 'data');
        $outside = $this->pmssWriteFile($root.'/outside', 'keep');
        $this->assertTrue(link($linked, $root.'/hardlink'));
        $this->assertTrue(symlink($outside, $tree.'/link'));
        chmod($regular, 0600);
        chmod($linked, 0600);
        chmod($outside, 0600);

        $result = $this->pmssExecShellCommand(\pmssUserEntryChmodCommand($tree, 0755, true), [], '');
        $this->assertSame(0, $result['rc']);
        clearstatcache(true);
        $this->assertSame(0755, fileperms($regular) & 0777);
        $this->assertSame(0600, fileperms($linked) & 0777);
        $this->assertSame(0600, fileperms($outside) & 0777);
        $this->assertTrue(is_link($tree.'/link'));
    }

    public function testCommandsQuotePathsAndBoundSingleEntryChanges(): void
    {
        $path = "/tmp/account path'quoted";

        $this->assertStringContainsAllStrings([escapeshellarg($path).' -maxdepth 0 -not -type l',
            '-links 1 \\) -exec chmod 0750'], \pmssUserEntryChmodCommand($path, 0750));
        $this->assertThrows(\InvalidArgumentException::class, static function () use ($path): void {
            \pmssUserEntryChmodCommand($path, -1);
        });
        $this->assertThrows(\InvalidArgumentException::class, static function () use ($path): void {
            \pmssUserEntryChmodCommand($path, 010000);
        });
    }

    public function testUpdaterCallSitesUseTheSharedCommands(): void
    {
        $rutorrent = $this->pmssReadRepoFile('scripts/lib/update/users/rutorrentAssets.php')
            .$this->pmssReadRepoFile('scripts/lib/update/users/rutorrentUpgrade.php');
        $http = $this->pmssReadRepoFile('scripts/lib/update/users/http.php');
        $this->assertStringContainsString('pmssRutorrentAccountStep(', $rutorrent);
        $this->assertStringContainsAndOmitsStrings(['pmssBuildUserShellCommand($user, $copyCommand)'],
            ['pmssUserEntryChownCommand($irssiDir'], $http);
        // Root never walks an account tree recursively in the user maintenance code (ADR 0121): the shared single-entry commands do the work.
        $offenders = [];
        foreach ($this->pmssRepoFiles('scripts/lib/update/users', '/\.php$/D') as $path => $file) {
            $source = (string) file_get_contents($file->getPathname());
            foreach (['chown -R', 'chmod -R'] as $recursive) {
                if (strpos($source, $recursive) !== false) $offenders[] = $path.' ('.$recursive.')';
            }
        }
        $this->assertSame([], $offenders);
    }

    /** Plugin maintenance runs every account-side step through the account step and never as a root chown. */
    public function testPluginMaintenanceActsThroughTheAccountWithSingleEntryCommands(): void
    {
        [$fresh, $existing] = $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('PluginStepsFixture', 'scripts/lib/update/users/rutorrentAssets.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/outputFixture.php'), true).';'
            .'require '.var_export($this->pmssRepoPath('scripts/lib/update/runtime/commands.php'), true).'; '
            .'function pmssUserContextIdentity($ctx) { return [$ctx["user"], $ctx["home"]]; } '
            .'function file_exists($path) { return in_array($path, $GLOBALS["exists"], true); } '
            .'function pmssReadRegularFileContentsVerified($path, $owner, $limit) { return null; } '
            .'function pmssResolvePathFromEnv($key, $default) { return "/fixture/skel"; } '
            .'function pmssRutorrentInstallSkeletonTree($user, $home, $source, $destination, $label) { $GLOBALS["steps"][] = [$label, $source, $destination]; return true; } '
            .'function pmssRutorrentAccountStep($user, $home, $label, $command) { $GLOBALS["steps"][] = [$label, $command]; return 0; } '
            )
            .'$home = "/fixture/home/fixtur01"; $share = $home."/www/rutorrent/share"; '
            .FunctionObservationTestCase::pmssObservationRowsSource('foreach ([[], [$home."/www/rutorrent/plugins/cpuload", $home."/www/rutorrent/plugins/unpack", $share."/users/fixtur01", $share."/settings/rss"]] as $exists) { '
            .'$GLOBALS["steps"] = []; \pmssTestingStdoutCapture(__NAMESPACE__."\\\\pmssUserEnsurePlugins", [["user" => "fixtur01", "home" => $home]]); $rows[] = $GLOBALS["steps"]; } '));
        $home = '/fixture/home/fixtur01';
        $this->assertSame([
            ['Installing unpack plugin', '/fixture/skel/www/rutorrent/plugins/unpack', $home.'/www/rutorrent/plugins'],
            ['Setting unpack plugin permissions', \pmssUserEntryChmodCommand($home.'/www/rutorrent/plugins/unpack', 0755, true)],
            ['Creating ruTorrent RSS settings directory', 'mkdir -p '.escapeshellarg($home.'/www/rutorrent/share/settings/rss')],
        ], $fresh);
        $this->assertSame([
            ['Removing deprecated cpuload plugin', 'rm -rf -- '.escapeshellarg($home.'/www/rutorrent/plugins/cpuload')],
            ['Creating ruTorrent torrents directory', 'mkdir -p '.escapeshellarg($home.'/www/rutorrent/share/users/fixtur01/torrents')],
        ], $existing);
        $this->assertStringNotContainsString('chown', json_encode([$fresh, $existing]));
    }
}
