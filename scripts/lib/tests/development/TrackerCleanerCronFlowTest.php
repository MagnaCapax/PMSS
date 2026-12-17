<?php
namespace PMSS\Tests;
require_once __DIR__.'/../common/TestCase.php';

final class TrackerCleanerCronFlowTest extends TestCase
{
    private function torrentBytes(array $trackers): string
    {
        $text = static function (string $value): string { return strlen($value).':'.$value; };
        $tiers = implode('', array_map(static function (string $tracker) use ($text): string { return 'l'.$text($tracker).'e'; }, $trackers));
        return 'd8:announce'.$text($trackers[0]).'13:announce-listl'.$tiers.'e4:infod6:lengthi1e4:name1:a12:piece lengthi16384e6:pieces20:'.str_repeat('A', 20).'ee';
    }

    /** Run pmssTrackerCleanerRunUser on a fixture home with the log, change log and backup steps recorded. */
    private function runTrackerCleaner(string $homeRoot, string $user, ?int $accountUid = null): array
    {
        $script = <<<'PHP'
namespace TrackerRunFixture;
function pmssTrackerCleanerWriteUserVerboseLog($user, $payload) { $GLOBALS['log'] .= $payload; }
function pmssTrackerCleanerAppendUserChangeLog($user, $changes, $homeRoot = '/home') { return ''; }
// The account's uid is looked up by name; a fixture may name a different one.
function posix_getpwnam($user) { return $GLOBALS['accountUid'] === null ? \posix_getpwnam($user) : ['uid' => $GLOBALS['accountUid'], 'gid' => $GLOBALS['accountUid']]; }
function pmssTrackerCleanerBackupTorrent($user, $torrentPath, $backupDir, $backupsRoot, $removed) { $GLOBALS['backups'][] = basename($torrentPath); return ['ok' => true, 'stop_reason' => '', 'verbose_log' => '']; }
PHP;
        $script .= '$GLOBALS["log"] = ""; $GLOBALS["backups"] = []; $GLOBALS["accountUid"] = '.var_export($accountUid, true).'; require_once '.var_export($this->pmssRepoPath('scripts/lib/trackerCleaner.php'), true).'; require_once '.var_export($this->pmssRepoPath('scripts/lib/user/watchdog.php'), true).';'
            .implode('', array_map(function (string $file): string { return 'require_once '.var_export($this->pmssRepoPath('scripts/lib/devristo/'.$file), true).';'; }, ['Torrent.php', 'Bee.php', 'File.php']))
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/trackerCleaner/run.php', 'TrackerRunFixture')
            .'$modified = 0; $work = $changes = false; ob_start();'
            .'$stop = pmssTrackerCleanerRunUser('.var_export($user, true).', pmssTrackerCleanerBlockRules(), time() + 600, 50, 50, $modified, $work, $changes, $summary, '.var_export($homeRoot, true).');'
            .'ob_end_clean(); echo json_encode([$stop, $GLOBALS["backups"], $GLOBALS["log"], $modified]);';
        $result = $this->pmssExecInlinePhp($script, ['PMSS_TEST_MODE' => '1']);
        return $this->pmssDecodeJsonArray($result['output'], $result['output']);
    }

    public function testTrackerCleanerReadsOnlyFilesTheAccountOwns(): void
    {
        // The account's uid comes from its name. A torrent file owned by another uid is never read, rewritten or backed up;
        // the same file is cleaned when the account is its owner.
        $user = $this->pmssCurrentOwner();
        $root = $this->pmssMakeTempDir('pmss-tracker-cleaner-owner-');
        $blocked = $this->torrentBytes(['https://tracker.coppersurfer.tk/announce', 'https://good.example.invalid/announce']);
        $this->pmssWriteFiles($root, [$user.'/www/.keep' => '', $user.'/session/real.torrent' => $blocked]);
        $torrent = $root.'/'.$user.'/session/real.torrent';
        $owner = fileowner($torrent);

        [$stop, $backups, $log, $modified] = $this->runTrackerCleaner($root, $user, $owner + 1);
        $this->assertSame([[], 0], [$backups, $modified], $log);
        $this->assertStringContainsString('torrent_skip reason=unreadable file=real.torrent', $log);
        $this->assertSame($blocked, file_get_contents($torrent), 'A file of another owner is left as it is');

        [$stop, $backups, $log, $modified] = $this->runTrackerCleaner($root, $user, $owner);
        $this->assertSame([['real.torrent'], 1], [$backups, $modified], $log);
        $this->assertStringNotContainsString('coppersurfer', (string) file_get_contents($torrent), 'The account\'s own file is cleaned');
    }
    public function testTrackerCleanerReadsOnlyTheAccountsOwnPlainTorrentFiles(): void
    {
        $user = $this->pmssCurrentOwner();
        $root = $this->pmssMakeTempDir('pmss-tracker-cleaner-');
        $blocked = $this->torrentBytes(['https://tracker.coppersurfer.tk/announce', 'https://good.example.invalid/announce']);
        $this->pmssWriteFiles($root, [
            $user.'/www/.keep' => '', $user.'/session/real.torrent' => $blocked, 'outside/linked-target.torrent' => $blocked, 'outside/hard-target.torrent' => $blocked,
            'elsewhere/session/other.torrent' => $blocked,
        ]);
        symlink($root.'/outside/linked-target.torrent', $root.'/'.$user.'/session/linked.torrent');
        link($root.'/outside/hard-target.torrent', $root.'/'.$user.'/session/hard.torrent');

        [$stop, $backups, $log, $modified] = $this->runTrackerCleaner($root, $user);
        $this->assertSame(['', ['real.torrent'], 1], [$stop, $backups, $modified], 'Only the account\'s own plain file is cleaned and backed up: '.$log);
        $this->assertStringNotContainsString($blocked, (string) file_get_contents($root.'/'.$user.'/session/real.torrent'));
        $this->assertSame([$blocked, $blocked], [file_get_contents($root.'/outside/linked-target.torrent'), file_get_contents($root.'/outside/hard-target.torrent')], 'Linked files are never rewritten');

        // A planted opt-out marker, even as a link, or a session directory that is a link: nothing is read.
        foreach (['marker link' => [$user.'/.rtorrentDisable', 'rtorrent_disabled'], 'session link' => [null, 'session_path_unsafe']] as $label => [$marker, $reason]) {
            $home = $this->pmssMakeTempDir('pmss-tracker-cleaner-skip-');
            $this->pmssWriteFile($home.'/target/session/real.torrent', $blocked);
            $this->pmssEnsureDir($home.'/'.$user.'/session');
            $this->pmssEnsureDir($home.'/'.$user.'/www');
            $this->pmssWriteFile($home.'/'.$user.'/session/real.torrent', $blocked);
            if ($marker !== null) {
                symlink($home.'/target', $home.'/'.$marker);
            } else {
                $this->assertTrue(@rename($home.'/'.$user.'/session', $home.'/'.$user.'/session.moved') && symlink($home.'/target/session', $home.'/'.$user.'/session'));
            }
            [$stop, $backups, $log] = $this->runTrackerCleaner($home, $user);
            $this->assertSame([], $backups, $label);
            $this->assertStringContainsString('user_skip reason='.$reason, $log, $label);
            $this->assertSame($blocked, file_get_contents($home.'/target/session/real.torrent'));
        }
    }
}
