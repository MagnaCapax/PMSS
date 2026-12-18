<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/MiniMachineCaseTrait.php';

class UserPermissionsLargeHomeGuardTest extends TestCase
{
    use MiniMachineCaseTrait;

    /** A string describing which of the machine's /home changes mention the path. @param string[] $changes */
    private function touching(array $changes, string $path): array
    {
        return array_values(array_filter($changes, static function (string $change) use ($path): bool {
            return strpos($change, $path) !== false;
        }));
    }

    public function testLargeHomePermissionWalksStayPrunedAndTargeted(): void
    {
        // The real permission command on a home with bulk payload and application-managed trees. Its owner walk never enters ~/data or
        // ~/.local; its mode walk normalises only the directories the account owns and never touches payload files, ~/.local, or a
        // directory of another owner with what lies in it. Where it is meant to work (the rest of the home) it does.
        $m = $this->miniMachine();
        $m->account('fixtur01', 1001);
        foreach (['/run/pmss/locks' => 0700, '/var/log/pmss' => 0755, '/var/lib/pmss' => 0755] as $directory => $mode) {
            $m->mkdir($directory, $mode);
        }
        $home = '/home/fixtur01';
        $m->put($home.'/data/payload', "x\n", 0777);
        $m->put($home.'/data/rootowned', "x\n", 0600);
        $m->put($home.'/data/mine/file', "x\n", 0666);
        $m->put($home.'/data/foreign/file', "x\n", 0666);
        $m->put($home.'/data/foreign/deeper/file', "x\n", 0666);
        $m->put($home.'/.local/share/app/state', "x\n", 0666);
        $m->put($home.'/.local/share/rootfile', "x\n", 0600);
        $m->put($home.'/watch/sub/file', "x\n", 0644);
        $m->put($home.'/watch/foreign', "x\n", 0644);
        $m->put($home.'/.bashrc', "# rc\n", 0777);
        $m->put($home.'/www/index.php', "<?php\n", 0755);
        $m->owner($home, 1001, 1001, true);
        foreach (['/data/rootowned' => [0, 0], '/.local/share/rootfile' => [0, 0], '/data/foreign' => [2005, 2005], '/data/foreign/file' => [2005, 2005],
            '/data/foreign/deeper' => [2005, 2005], '/data/foreign/deeper/file' => [2005, 2005], '/watch/foreign' => [2005, 2005]] as $path => [$uid, $gid]) {
            $m->owner($home.$path, $uid, $gid);
        }
        $run = $m->run(['php', '/scripts/util/userPermissions.php', 'fixtur01']);
        $this->assertSame(0, $run['rc'], 'exit code: '.$run['output']);
        $changes = $run['changes'];
        $inHome = $this->touching($changes, $home);
        $this->assertTrue(in_array('mode /home/fixtur01 0755 -> 1770', $changes, true), 'the home itself is not repaired: '.implode(' | ', $inHome));
        $this->assertTrue(in_array('mode /home/fixtur01/www/index.php 0755 -> 0644', $changes, true), 'served files keep an exec bit: '.implode(' | ', $inHome));
        $this->assertTrue(in_array('mode /home/fixtur01/watch/sub/file 0644 -> 0750', $changes, true), 'the targeted walks did not run: '.implode(' | ', $inHome));
        $this->assertTrue(in_array('owner /home/fixtur01/watch/foreign 2005:2005 -> 1001:1001', $changes, true), 'a foreign owner outside data is not repaired: '.implode(' | ', $inHome));
        $this->assertTrue(in_array('owner /home/fixtur01/.bashrc 1001:1001 -> 0:0', $changes, true) && in_array('mode /home/fixtur01/.bashrc 0777 -> 0644', $changes, true), 'the managed shell file is not root\'s 0644');
        $this->assertSame([], array_values(array_filter($changes, static function (string $change): bool {
            return strpos($change, 'owner ') === 0 && strpos($change, '/home/fixtur01/data/') !== false;
        })), 'the owner walk entered ~/data');
        $this->assertSame([], $this->touching($changes, '/.local'), '~/.local was walked');
        $this->assertSame([], array_values(array_filter($this->touching($changes, '/data/'), static function (string $change): bool {
            return !in_array($change, ['mode /home/fixtur01/data/mine 0755 -> 0750'], true);
        })), 'payload files, entries of another owner or what lies in them were changed: '.implode(' | ', $this->touching($changes, '/data/')));
        $this->assertTrue(in_array('mode /home/fixtur01/data/mine 0755 -> 0750', $changes, true), 'a directory of the account in ~/data is not normalised');
    }
    /** The legacy permission step hands the configuration files to root and sets their modes only through the checked owner and mode helpers. */
    public function testLegacyPermissionStepsSelectOnlyDirectRegularEntries(): void
    {
        $home = $this->pmssMakeTempDir('pmss-legacy-permissions-');
        foreach (['.rtorrent.rc', 'www/rutorrent/conf/config.php', 'www/rutorrent/conf/plugins.ini'] as $file) $this->pmssWriteFile($home.'/'.$file, 'fixture');
        $path = $this->pmssRepoPath('scripts/util/setupUserHomePermissions.php');
        $stubs = <<<'STUBS'
namespace LegacyPermissionsFixture;
class userFilesystem { public static function requireCliUserHome(...$a) { return ['username' => 'fixtur01', 'homeDir' => $GLOBALS['home']]; } }
function note(...$event) { $GLOBALS['events'][] = $event; }
function posix_getpwnam($name) { return ['uid' => 4242, 'gid' => 4242]; }
function pmssUserPermissionsOwnerApply($home, $path, $owner) { note('owner', $path, $owner); }
function pmssUserPermissionsModeApply($user, $home, $uid, $path, $mode) { note('mode', $path, decoct($mode), $uid); }
STUBS;
        $script = '$GLOBALS["events"] = []; $GLOBALS["home"] = '.var_export($home, true).'; $argv = ["setupUserHomePermissions.php", "fixtur01"]; eval('.var_export($stubs, true).');'
            .'eval("namespace LegacyPermissionsFixture;".str_replace("__DIR__", '.var_export(var_export(dirname($path), true), true)
            .', substr(\file_get_contents('.var_export($path, true).'), strpos(\file_get_contents('.var_export($path, true).'), "<?php") + 5))); echo "\n@@".json_encode($GLOBALS["events"]);';
        $result = $this->pmssExecInlinePhp($script);
        $events = $this->pmssDecodeJsonArray(substr($result['output'], (int) strrpos($result['output'], '@@') + 2), $result['output']);
        $expected = [];
        foreach (['/.rtorrent.rc', '/www/rutorrent/conf/config.php', '/www/rutorrent/conf/plugins.ini'] as $target) {
            $expected[] = ['owner', $home.$target, 'root:root'];
            $expected[] = ['mode', $home.$target, '775', 4242];
        }
        $expected[] = ['mode', $home.'/.lighttpd/custom.d', '750', 4242];
        $this->assertSame($expected, $events);
    }
}
