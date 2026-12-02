<?php
/** Characterize ruTorrent upgrade command order, share selection and failure cutoffs. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class RutorrentUpgradeCharacterizationTest extends TestCase
{
    public function testShareModesKeepExactCommandsAndSuccessOutput(): void
    {
        foreach ([false, true] as $durable) {
            $result = $this->observe($durable);
            $this->assertSame([$this->expectedSteps($durable), null, $this->progress()], $result);
        }
    }

    public function testFailedMutationsStopBeforeLaterUpgradeSteps(): void
    {
        $errors = ['Unable to back up ruTorrent before upgrade', 'Unable to copy ruTorrent skeleton during upgrade',
            'Unable to restore ruTorrent configuration', 'Unable to restore ruTorrent share state'];
        foreach ([false, true] as $durable) {
            foreach ($errors as $at => $error) {
                $result = $this->observe($durable, ['failAt' => $at]);
                $this->assertSame(array_slice($this->expectedSteps($durable), 0, $at + 1), $result[0]);
                $this->assertSame($error, $result[1]);
                $this->assertSame($this->progress($at), $result[2]);
            }
        }
    }

    public function testSkipConditionsAndUnexpectedShareLinkDoNotMutate(): void
    {
        foreach ([['expected' => ''], ['index' => null], ['backup' => true], ['index' => 'new']] as $state) {
            $this->assertSame([[], null, ''], $this->observe(false, $state));
        }
        $this->assertSame([[], 'Refusing ruTorrent upgrade with an unexpected share symlink', ''],
            $this->observe(false, ['unexpectedLink' => true]));
    }

    /** All filesystem observations and mutations are intercepted in a private PHP process. */
    private function observe(bool $durable, array $state = []): array
    {
        $state += ['durable' => $durable, 'expected' => sha1('new'), 'index' => 'old', 'backup' => false, 'unexpectedLink' => false];
        $script = 'namespace RutorrentUpgradeFixture; require_once '.var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';'.<<<'PHP'
function pmssUserContextIdentity($ctx) { return [$ctx['user'], $ctx['home']]; }
function pmssReadRegularFileContentsVerified($path, $owner, $limit) { return $GLOBALS['state']['index']; }
function file_exists($path) { return $GLOBALS['state']['backup']; }
function is_link($path) { return strpos($path, '/www/') !== false && ($GLOBALS['state']['durable'] || $GLOBALS['state']['unexpectedLink']); }
function is_dir($path) { return true; }
function readlink($path) { return $GLOBALS['state']['unexpectedLink'] ? 'outside' : '../../.local/share/pmss/rutorrent/share'; }
function pmssPathTargetIsSafe($path, $directory) { return true; }
function pmssUserWebRootMigrationRelativeTarget($home, $path, $durable) { return '../../.local/share/pmss/rutorrent/share'; }
function pmssResolvePathFromEnv($key, $fallback) { return '/fixture/skel'; }
function pmssRutorrentAccountStep($user, $home, $label, $command) {
    $GLOBALS['steps'][] = [$label, $command];
    return ($GLOBALS['state']['failAt'] ?? null) === count($GLOBALS['steps']) - 1 ? 1 : 0;
}
function pmssRutorrentInstallSkeletonTree($user, $home, $source, $destination, $label) {
    $GLOBALS['steps'][] = [$label, $source, $destination];
    return ($GLOBALS['state']['failAt'] ?? null) !== count($GLOBALS['steps']) - 1;
}
function updateRutorrentConfig($user, $port) { $GLOBALS['steps'][] = ['config', $user, $port]; }
function pmssUserEntryChmodCommand($path, $mode, $recursive) { return 'mode '.$path.' '.$mode.' '.(int) $recursive; }
PHP;
        $module = 'scripts/lib/update/users/rutorrentUpgrade.php';
        if (!is_file($this->pmssRepoPath($module))) $module = 'scripts/lib/update/users/rutorrent.php';
        // Load only the upgrade API so baseline helper declarations cannot replace the intercepted commands.
        $source = $this->pmssReadRepoFile($module);
        $start = strpos($source, 'function pmssUserUpgradeRutorrent(');
        $end = strpos($source, "\n}\n", $start) + 3;
        $script .= 'eval('.var_export('namespace RutorrentUpgradeFixture; use \\RuntimeException;'.substr($source, $start, $end - $start), true).');';
        $script .= '$GLOBALS["state"] = '.var_export($state, true).'; $GLOBALS["steps"] = [];';
        $script .= <<<'PHP'
[$error, $output] = \pmssTestingStdoutCapture(static function () {
    try { pmssUserUpgradeRutorrent(['user' => 'fixtur01', 'home' => '/fixture/home/fixtur01', 'rutorrent_index_sha' => $GLOBALS['state']['expected']]); }
    catch (\RuntimeException $exception) { return $exception->getMessage(); }
});
echo json_encode([$GLOBALS['steps'], $error, $output]);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }

    private function expectedSteps(bool $durable): array
    {
        $path = '/fixture/home/fixtur01/www/rutorrent';
        $backup = '/fixture/home/fixtur01/www/oldRutorrent-3';
        return [
            ['Backing up existing ruTorrent', "mv '{$path}' '{$backup}'"],
            ['Copying new ruTorrent from skel', '/fixture/skel/www/rutorrent', '/fixture/home/fixtur01/www'],
            ['Restoring ruTorrent config.php', "cp '{$backup}/conf/config.php' '{$path}/conf/'"],
            $durable ? ['Restoring durable ruTorrent share link', "rm -rf -- '{$path}/share' && ln -s -- '../../.local/share/pmss/rutorrent/share' '{$path}/share'"]
                : ['Restoring ruTorrent share directory', "cp -r '{$backup}/share/.' '{$path}/share/'"],
            ['config', 'fixtur01', 1],
            ['Setting ruTorrent permissions', 'mode '.$path.' 489 1'],
        ];
    }

    private function progress(int $failedAt = 3): string
    {
        $text = "****** Updating ruTorrent\n******* Backing up old as 'oldRutorrent-3'\n";
        if ($failedAt >= 1) $text .= "******* Copying new ruTorrent from skel\n";
        if ($failedAt >= 2) $text .= "******* Configuring\n";
        return $text;
    }
}
