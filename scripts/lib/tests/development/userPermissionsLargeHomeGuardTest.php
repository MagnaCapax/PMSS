<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class UserPermissionsLargeHomeGuardTest extends TestCase
{
    public function testLargeHomePermissionWalksStayPrunedAndTargeted(): void
    {
        $dataPrune = <<<'PHP'
escapeshellarg("/home/{$thisUser}/data").' -prune -o';
PHP;
        $localPrune = <<<'PHP'
escapeshellarg("/home/{$thisUser}/.local").' -prune -o';
PHP;
        $uidFilter = <<<'PHP'
pmssOwnerIdSetFindPredicate('-uid', (int) $userIds['uid'], $uidRanges)
PHP;
        $gidFilter = <<<'PHP'
pmssOwnerIdSetFindPredicate('-gid', (int) $userIds['gid'], $gidRanges)
PHP;
        $ownerSpec = <<<'PHP'
escapeshellarg($userIds['uid'].':'.$userIds['gid'])
PHP;

        $source = $this->pmssReadRepoFile('scripts/lib/user/permissionsPolicy.php')
            .$this->pmssReadRepoFile('scripts/lib/user/permissionsOwnership.php')
            .$this->pmssReadRepoFile('scripts/lib/user/permissions.php');
        $this->assertStringContainsAndOmitsStrings([
            '["/home/{$thisUser}/data", 0750],',
            '"/home/{$thisUser}/.resourceData",',
            '"/home/{$thisUser}/.throttle",',
            '["/home/{$thisUser}/.notifyEmail", 0640],',
            '["/home/{$thisUser}/.notifyEmail", "root:{$thisUser}"],',
            $dataPrune,
            $localPrune,
            '["/home/{$thisUser}/data", "{$thisUser}:{$thisUser}"],',
            $uidFilter,
            $gidFilter,
            $ownerSpec,
            "require_once __DIR__.'/subordinateIds.php';",
            '-execdir chown -h %s {} +',
            'find %s -xdev -ignore_readdir_race \( -path %s -o -path %s -o -type d -not -uid %d \) -prune -o -type d -not -perm 0750 -exec chmod 0750 {} +',
            'escapeshellarg("/home/{$thisUser}/.config"),',
            '["/home/{$thisUser}/.config", 0770, true, true],',
            'find %s -xdev -ignore_readdir_race -type d -not -uid %d -prune -o -type f -links 1 -uid %d -perm /0111 -exec chmod a-x {} +',
            '$predicate = !empty($item[2]) ? sprintf(',
            '\( -not -user %s -o -not -group %s \)',
            "pmssUserPermissionsOwnerApply(\$homeDir, \$path, \$owner, \$predicate, \$predicate !== '');",
        ], [
            '["/home/{$thisUser}/data", 0750, true],' => 'Expected data tree chmod to avoid recursive mode',
            '["/home/{$thisUser}/.config", 0770, true],' => '~/.config is strip-only so owner-only modes survive (#1217)',
            "pmssRun(sprintf('chown %s%s %s'" => 'Direct ownership command must stay out of the account tree',
            "pmssRun(sprintf('chmod %s%o %s'" => 'Direct mode command must stay out of the account tree',
        ], $source);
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
