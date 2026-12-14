<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once dirname(__DIR__, 2).'/update.php';
require_once dirname(__DIR__, 2).'/update/users/filesystem.php';
require_once dirname(__DIR__, 2).'/testing/filesystem.php';

/** www/data and www/watch are restored by the account runner, never by root, and found links stay (#1362). */
class WebRootDataWatchLinkAccountTest extends FunctionObservationTestCase
{
    private $homeRoot;
    private $home;

    protected function setUp(): void
    {
        $this->homeRoot = $this->pmssMakeTrackedHomeRoot('pmss-data-watch-');
        $this->home = $this->pmssEnsureUserWebHome($this->homeRoot, $this->pmssFixtureUserForCurrentUid('linkuser'));
        foreach (['data', 'watch'] as $name) $this->pmssEnsureDir($this->home.'/'.$name, 0750);
    }

    public function testMissingLinksAreCreatedByTheAccountRunner(): void
    {
        [$runs, $logs] = $this->ensure('real');
        $this->assertSame([$this->expectedRun('data'), $this->expectedRun('watch')], $runs);
        foreach (['data', 'watch'] as $name) {
            $this->assertSame(['../'.$name, posix_geteuid()], [readlink($this->home.'/www/'.$name), lstat($this->home.'/www/'.$name)['uid']]);
            $this->pmssAssertMessagesContain($logs, 'Restored www/'.$name.' symlink');
        }
    }

    public function testExistingAccountLinkIsKept(): void
    {
        $this->assertTrue(symlink('../data', $this->home.'/www/data'));
        $before = lstat($this->home.'/www/data')['ino'];
        [$runs] = $this->ensure('real');
        clearstatcache();
        $this->assertSame([[$this->expectedRun('watch')], $before], [$runs, lstat($this->home.'/www/data')['ino']]);
    }

    public function testPlantedLinksAreNeitherReplacedNorFollowed(): void
    {
        $outside = $this->pmssMakeTempDir('pmss-data-watch-outside-');
        $this->assertTrue(symlink($outside, $this->home.'/www/data') && symlink('../elsewhere', $this->home.'/www/watch'));
        [$runs, $logs] = $this->ensure('real');
        $this->assertSame([[], $outside, '../elsewhere', ['.', '..']],
            [$runs, readlink($this->home.'/www/data'), readlink($this->home.'/www/watch'), scandir($outside)]);
        $this->pmssAssertMessagesContain($logs, 'Refusing to replace unexpected www/data symlink');
    }

    public function testLinkPlantedAfterTheChecksAndRefusedRunsLeaveNoRootLink(): void
    {
        $outside = $this->pmssMakeTempDir('pmss-data-watch-race-');
        foreach (['refuse' => false, 'race' => $outside] as $mode => $expected) {
            [$runs, $logs] = $this->ensure($mode, $outside);
            $this->assertSame([$this->expectedRun('data'), $this->expectedRun('watch')], $runs, $mode);
            foreach (['data', 'watch'] as $name) {
                $this->assertSame($expected, @readlink($this->home.'/www/'.$name), $mode.' '.$name);
                $this->pmssAssertMessagesContain($logs, 'Unable to restore www/'.$name.' symlink');
            }
        }
        $this->assertSame(['.', '..'], scandir($outside));
    }

    private function expectedRun(string $name): array
    {
        $link = $this->home.'/www/'.$name;
        return [[$link], 'ln -sT -- '.escapeshellarg('../'.$name).' '.escapeshellarg($link)];
    }

    /** Run the real writer in a child that records each account run; race plants a link first. */
    private function ensure(string $mode, string $plant = ''): array
    {
        $script = 'ob_start();';
        foreach (['update.php', 'update/users/context.php', 'update/users/filesystem.php', 'update/users/webRoot.php'] as $file) {
            $script .= 'require_once '.var_export(dirname(__DIR__, 2).'/'.$file, true).';';
        }
        $script .= <<<'PHP'
function logMessage($message) { $GLOBALS['logs'][] = $message; }
function pmssUserWebRootMigrationRun($user, $home, $paths, $command, $input = null) {
    $GLOBALS['runs'][] = [$paths, $command];
    if ($GLOBALS['mode'] === 'race') symlink($GLOBALS['plant'], $paths[0]);
    return $GLOBALS['mode'] !== 'refuse' && \pmssUserWebRootMigrationRun($user, $home, $paths, $command, $input);
}
PHP;
        $script = $this->pmssObservationFunctionsFixture('DataWatchLinkFixture', ['pmssUserEnsureWebRootSymlinks'], $script, [])
            .'$GLOBALS["runs"] = $GLOBALS["logs"] = []; $GLOBALS["mode"] = '.var_export($mode, true).';'
            .'$GLOBALS["plant"] = '.var_export($plant, true).'; pmssUserEnsureWebRootSymlinks(["user" => '
            .var_export(basename($this->home), true).', "home" => '.var_export($this->home, true).']);'
            .'ob_end_clean(); echo json_encode([$GLOBALS["runs"], $GLOBALS["logs"]]);';
        return $this->pmssRunInlinePhpJson($script, ['PMSS_HOME_DIR' => $this->homeRoot]);
    }
}
