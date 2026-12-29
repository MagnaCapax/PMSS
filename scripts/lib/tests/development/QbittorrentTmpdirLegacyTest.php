<?php
/** Verify legacy watchdog and panel launches inherit account-local scratch paths. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

final class QbittorrentTmpdirLegacyTest extends TestCase
{
    public function testBareWatchdogLaunchExportsTmpdirAndRefusesFilesAndLinks(): void
    {
        $this->assertSame(1, preg_match("/return pmssBuildUserServiceShellCommand\(\\\$thisUser, '([^']+)'\);/",
            $this->pmssReadRepoFile('scripts/cron/checkQbittorrentInstances.php'), $match));
        foreach (['/bin/dash', '/bin/bash'] as $shell) {
            foreach (['missing', 'directory', 'file', 'link', 'dangling'] as $layout) {
                $home = $this->scratchHome($layout);
                $binary = $this->pmssWriteFile($home.'/bin/qbittorrent-nox',
                    '#!/bin/sh'."\n".'printf "%s" "$TMPDIR" > "$HOME/child-env"'."\n");
                chmod($binary, 0700);
                $result = $this->pmssExecArgvCommand([$shell, '-c', $match[1]], [
                    'HOME' => $home, 'PATH' => $home.'/bin:'.getenv('PATH'), 'TMPDIR' => '/fixture/previous-tmp',
                ]);
                $safe = in_array($layout, ['missing', 'directory'], true);
                $this->assertSame($safe ? 0 : 1, $result['rc']);
                $this->assertSame($safe, is_file($home.'/child-env'));
                if ($safe) {
                    $this->assertSame($home.'/.tmp', file_get_contents($home.'/child-env'));
                    $this->assertSame(0700, fileperms($home.'/.tmp') & 0777);
                }
            }
        }
    }

    public function testLegacyPanelZshChildInheritsTmpdirAndRefusalsReachHttp409(): void
    {
        // This is the actual zsh path used by qbittorrent.php, with only the daemon replaced.
        $hasZsh = trim($this->pmssRunShellCommand('command -v zsh')) !== '';
        foreach (['missing', 'directory', 'file', 'link', 'dangling'] as $layout) {
            $home = $this->scratchHome($layout);
            $this->pmssWriteFile($home.'/www/qbittorrent.php', $this->pmssReadRepoFile('etc/skel/www/qbittorrent.php'));
            $this->pmssWriteFile($home.'/www/scriptsIncAppProcess.php', $this->pmssReadRepoFile('etc/skel/www/scriptsIncAppProcess.php'));
            $this->pmssWriteFile($home.'/www/scriptsInc.php', '<?php require_once '
                .var_export($this->pmssRepoPath('scripts/lib/testing/outputFixture.php'), true).';'.<<<'PHP'
require_once __DIR__.'/scriptsIncAppProcess.php';
function pmssFrontendActionRequest() { return 'start'; }
function pmssFrontendPostActionRequired() {}
function pmssFrontendToggleAction($file, $start, $stop) {
    [$result, $body] = \pmssTestingStdoutCapture($start);
    echo json_encode(['ok' => $result, 'status' => http_response_code(), 'tmp' => getenv('TMPDIR'), 'body' => $body]);
}
PHP
            );
            // A PATH stub records the real child's environment; no torrent daemon runs.
            $binary = $this->pmssWriteFile($home.'/bin/qbittorrent-nox',
                '#!/bin/sh'."\n".'printf "%s" "$TMPDIR" > "$HOME/child-env"'."\n");
            chmod($binary, 0700);
            // A host without zsh runs the same command line through sh, so the check never depends on the shell being installed.
            if (!$hasZsh) $this->pmssWriteExecutableFile($home.'/bin/zsh', "#!/bin/sh\nexec sh \"\$@\"\n");
            $result = $this->pmssExecArgvCommand([PHP_BINARY, $home.'/www/qbittorrent.php'], [
                'HOME' => $home, 'PATH' => $home.'/bin:'.getenv('PATH'), 'TMPDIR' => '/fixture/previous-tmp',
            ], '2>/dev/null');
            $safe = in_array($layout, ['missing', 'directory'], true);
            $this->assertSame(0, $result['rc']);
            $response = json_decode($result['output'], true);
            $this->assertSame('/fixture/previous-tmp', $response['tmp']);
            if ($safe) {
                $this->assertTrue($response['ok']);
                $this->assertSame('', $response['body']);
                // The endpoint backgrounds zsh: wait, up to 20 seconds on a loaded host, for our stub's small result file.
                for ($attempt = 0; $attempt < 2000 && !is_file($home.'/child-env'); $attempt++) usleep(10000);
                $this->assertSame($home.'/.tmp', file_get_contents($home.'/child-env'));
            } else {
                $this->assertFalse($response['ok']);
                $this->assertSame(409, $response['status']);
                $this->assertStringContainsString('~/.tmp', json_decode($response['body'], true)['message']);
                $this->assertFalse(file_exists($home.'/child-env'));
            }
        }
    }

    /** Build only disposable homes; leave unsafe scratch entries intact for inspection. */
    private function scratchHome(string $layout): string
    {
        $home = $this->pmssMakeTempDir('pmss-qbt-legacy-tmp-');
        if ($layout === 'directory') $this->pmssEnsureDir($home.'/.tmp', 0700);
        elseif ($layout === 'file') $this->pmssWriteFile($home.'/.tmp', 'keep');
        elseif ($layout === 'link' || $layout === 'dangling') {
            if ($layout === 'link') $this->pmssEnsureDir($home.'/target', 0700);
            symlink($home.'/target', $home.'/.tmp');
        }
        return $home;
    }
}
