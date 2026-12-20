<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';

/** All accounts use the existing panel listener; release state is written only by update. */
final class AccountUiDefaultServerMarkerStaticTest extends LibraryFixtureTestCase
{
    public function testPanelReleaseHasNoSeparateListenersMountsOrActivationReaders(): void
    {
        $listeners = $mounts = $readers = [];
        foreach (['scripts', 'etc'] as $directory) {
            foreach ($this->pmssRepoFiles($directory) as $path => $entry) {
                if ($entry->isLink() || strpos($path, 'scripts/lib/tests/') === 0) continue;
                $source = (string) file_get_contents($entry->getPathname());
                if (preg_match('/\blisten\s+(?:\[[^\]]+\]:|[0-9.]+:)?(?:844|845|846)\b/', $source)) $listeners[] = $path;
                if (preg_match('~\^/__pmss-ui-[ab]/~', $source)) $mounts[] = $path;
                if (strpos($source, 'pikkumiesEternals.enabled') !== false
                    && strpos($path, 'scripts/lib/userTransfer/') !== 0 && $path !== 'scripts/lib/update/apps/pikkumiesAgentboard.php') $readers[] = $path;
            }
        }
        $this->assertSame([], $listeners);
        $this->assertSame([], $mounts);
        $this->assertSame([], $readers);
    }

    /** Every update run publishes the release state before anything else, as a root-owned 0644 "enabled"; a dry run only says so. */
    public function testReleaseStateIsPublishedFirstOnEveryUpdateRun(): void
    {
        $script = $this->pmssLibraryFixture('EternalsFixture', 'scripts/lib/update/apps/pikkumiesAgentboard.php', ' define("PMSS_TEST_MODE", true); '
            .'function logmsg($message) { $GLOBALS["calls"][] = ["log", $message]; } '
            .'function pmssWriteManagedFile($path, $content, $owner, $group, $mode) { $GLOBALS["calls"][] = ["write", $path, $content, $owner, $group, $mode]; return !empty($GLOBALS["writeOk"]); } '
            .'function pmssPinnedRemoteAmd64OrSkip($name, $verb) { $GLOBALS["calls"][] = ["install-started"]; return false; } ')
            .FunctionObservationTestCase::pmssObservationRowsSource('foreach ([["published", false, true], ["write failed", false, false], ["dry run", true, true]] as [$name, $dry, $ok]) { '
            .'putenv("PMSS_DRY_RUN=".($dry ? "1" : "0")); $GLOBALS["writeOk"] = $ok; $GLOBALS["calls"] = []; pmssPikkumiesAgentboardInstall(); $rows[$name] = $GLOBALS["calls"]; }');
        $write = ['write', '/etc/seedbox/config/pikkumiesEternals.enabled', "enabled\n", 'root', 'root', 0644];
        $this->assertSame([
            'published' => [$write, ['log', '[OK] Pikkumies Eternals release state published'], ['install-started']],
            'write failed' => [$write, ['log', '[WARN] Pikkumies Eternals release state write failed'], ['install-started']],
            'dry run' => [['log', '[DRY RUN] Would publish Pikkumies Eternals release state'], ['install-started']],
        ], $this->pmssRunInlinePhpJson($script));
    }
}
