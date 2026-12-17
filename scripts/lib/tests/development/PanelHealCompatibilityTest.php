<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/** Billing's heal delivery is independent of the node's nightly panel update. */
final class PanelHealCompatibilityTest extends TestCase
{
    private const FILES = ['deluge', 'index', 'info', 'lighttpdRestart', 'qbittorrent', 'rclone',
        'rtorrentRestart', 'scriptsInc', 'scriptsIncActionJs', 'scriptsIncAppProcess', 'scriptsIncAppsHtml',
        'scriptsIncAppsStatus', 'scriptsIncBackup', 'scriptsIncBonus', 'scriptsIncCgroup', 'scriptsIncFiles',
        'scriptsIncFormat', 'scriptsIncFrontend', 'scriptsIncRestore', 'scriptsIncRestoreTar', 'stats',
        'storageHealthNotice', 'toggleApp', 'toggleAppCatalog', 'toggleAppRuntime', 'userMediaStackPanel',
        'userOpenClaw', 'userPasswords', 'userTrafficLimit', 'webCgroupMemoryStatus', 'welcome',
        'welcomeAnnouncements', 'welcomeMessage'];

    /** A healed page runs where none of the nightly panel files has arrived yet: it may not need one of them to load. */
    public function testEveryHealIncludeOfANightlyPhpFileIsGuardedByIsFile(): void
    {
        $www = $this->pmssEnsureDir($this->pmssMakeTempDir('pmss-heal-set-', 0755).'/www');
        foreach (self::FILES as $name) {
            $this->assertTrue(copy($this->pmssRepoPath('etc/skel/www/'.$name.'.php'), $www.'/'.$name.'.php'), $name);
        }
        foreach (self::FILES as $name) {
            $result = $this->pmssExecShellCommand('cd '.escapeshellarg($www).' && timeout --kill-after=5 30 '.escapeshellarg(PHP_BINARY)
                .' -d display_errors=1 -d html_errors=0 -d error_reporting=-1 '.escapeshellarg($name.'.php').' </dev/null');
            $this->assertSame(false, strpos($result['output'], 'Failed opening'),
                $name.' needs a file outside the heal set to load: '.substr($result['output'], 0, 300));
        }
    }
    public function testHealedToggleKeepsTheLegacyStartWithMissingOrOldNightlyHelpers(): void
    {
        foreach ([false, true] as $oldHelper) {
            $home = $this->pmssMakeTempDir('pmss-heal-toggle-');
            $file = $this->pmssWriteFile($home.'/www/scriptsIncAppProcess.php',
                $this->pmssReadRepoFile('etc/skel/www/scriptsIncAppProcess.php'));
            if ($oldHelper) $this->pmssWriteFile($home.'/www/configureTorrentClients.php', '<?php /* Old switch has no protected-start helpers. */');
            $script = 'require '.var_export($file, true).'; $calls=0;'
                .'$ok=pmssCustomerTorrentClientToggleStart("qbittorrent",function()use(&$calls){$calls++;},'
                .var_export($home, true).'); echo json_encode([$ok,$calls]);';
            $result = $this->pmssExecInlinePhp($script);
            $this->pmssAssertArraySubsetSame(['rc' => 0, 'output' => '[true,1]'], $result, $result['output'].' ');
        }
    }

    public function testHealedEndpointKeepsPasswordHelpersAndAcceptsAnOldVoidToggle(): void
    {
        $home = $this->pmssMakeTempDir('pmss-heal-endpoint-');
        $endpoint = $this->pmssWriteFile($home.'/www/qbittorrent.php', $this->pmssReadRepoFile('etc/skel/www/qbittorrent.php'));
        $this->pmssWriteFile($home.'/www/scriptsInc.php', <<<'PHP'
<?php
function pmssFrontendActionRequest() { return 'start'; }
function pmssFrontendPostActionRequired() {}
function pmssCustomerTorrentClientToggleStart() {}
function pmssFrontendToggleAction($file,$start,$stop) { $start(); }
PHP
        );
        $script = 'require '.var_export($endpoint, true).'; echo (http_response_code() ?: 200)."\\n";'
            .'echo pmssQbittorrentFrontendPreferenceSet("[Preferences]\\r\\nWebUI\\\\Port=8080\\r\\n", "WebUI\\\\Port", "23456");';
        $result = $this->pmssExecInlinePhp($script);
        $this->pmssAssertArraySubsetSame(['rc' => 0, 'output' => "200\n[Preferences]\nWebUI\\Port=23456"], $result, $result['output'].' ');
    }

    public function testNightlyPasswordHelperDoesNotAssumeNewHealDefinitionsAreLoaded(): void
    {
        $script = 'require '.var_export($this->pmssRepoPath('etc/skel/www/qbittorrentPassword.php'), true).';'
            .'echo json_encode(pmssQbittorrentFrontendPasswordApplyStopped("/must-not-be-read", "separate-secret"));';
        $result = $this->pmssExecInlinePhp($script);
        $this->pmssAssertArraySubsetSame(['rc' => 0, 'output' => 'false'], $result, $result['output'].' ');
    }
}
