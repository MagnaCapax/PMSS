<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/user/deluge.php';

/**
 * Account-configuration journeys for Deluge. userConfigureDeluge() is the function every account
 * configuration run reaches (package and add-on changes, Docker toggles, rebuilds); each case builds a
 * realistic account home from the shipped templates, runs it, and prints a transcript ([CASE UCnn] lines)
 * of the account's core.conf and hostlist.conf afterwards.
 */
class DelugeAccountConfigurationJourneysTest extends TestCase
{
    private $homeRoot = '';
    private $username = '';

    protected function setUp(): void
    {
        $this->pmssTrackEnvOverrides([
            'PMSS_SEEDBOX_CONFIG_DIR' => null, 'PMSS_HOME_DIR' => null,
            'PMSS_DRY_RUN' => null, 'PMSS_DELUGE_AUTH_TEMPLATE_PATH' => null,
        ]);
        $this->username = posix_getpwuid(posix_geteuid())['name'];
        $this->pmssAssignTempDirProperty('homeRoot', 'pmss-deluge-e2e-home-');
        putenv('PMSS_HOME_DIR='.$this->homeRoot);
        putenv('PMSS_SEEDBOX_CONFIG_DIR='.$this->pmssRepoPath('etc/seedbox/config'));
        putenv('PMSS_DELUGE_AUTH_TEMPLATE_PATH='.$this->pmssRepoPath('etc/seedbox/config/template.deluge.auth'));
        putenv('PMSS_DRY_RUN=1');
        $home = $this->home();
        @mkdir($home.'/dataUnfinished', 0755, true);
        @mkdir($home.'/.sessionDeluge', 0755, true);
        $this->pmssWriteFile($home.'/.config/deluge/auth', "localclient:seed:10\n");
        $this->pmssWriteFile($home.'/.delugeWebPort', '6201');
    }

    /** An add-on purchase re-runs account configuration: the owner's Deluge preferences survive. */
    public function testUC01AddOnPurchaseKeepsTheOwnersPreferences(): void
    {
        $this->seedAccountConfig(['download_location' => $this->home().'/data/downloads', 'move_completed_path' => $this->home().'/data/done',
            'move_completed' => true, 'max_connections_per_torrent' => 33, 'max_half_open_connections' => 12, 'max_active_seeding' => 41]);
        $this->configure();
        $this->say('UC01', 'disk add-on purchase re-runs account configuration', ['download_location', 'move_completed_path',
            'move_completed', 'max_connections_per_torrent', 'max_half_open_connections', 'max_active_seeding']);
        $config = $this->config();
        $this->assertSame($this->home().'/data/downloads', $config['download_location']);
        $this->assertSame(33, $config['max_connections_per_torrent']);
        $this->assertSame(41, $config['max_active_seeding']);
        $this->assertTrue($config['move_completed']);
    }

    /** A Docker toggle re-runs configuration: shared-host safety limits return, the rest stays. */
    public function testUC02DockerToggleRestoresSafetyLimitsOnly(): void
    {
        $this->seedAccountConfig(['max_connections_global' => 9000, 'max_upload_slots_global' => 400, 'max_active_limit' => 9999,
            'max_active_downloading' => 99, 'pre_allocate_storage' => false, 'share_ratio_limit' => 3.5]);
        $this->configure();
        $this->say('UC02', 'Docker toggle with the safety limits raised by the owner', ['max_connections_global', 'max_upload_slots_global',
            'max_active_limit', 'max_active_downloading', 'pre_allocate_storage', 'share_ratio_limit']);
        $config = $this->config();
        $this->assertSame(300, $config['max_connections_global']);
        $this->assertSame(15, $config['max_upload_slots_global']);
        $this->assertSame(500, $config['max_active_limit']);
        $this->assertSame(5, $config['max_active_downloading']);
        $this->assertTrue($config['pre_allocate_storage']);
        $this->assertSame(3.5, $config['share_ratio_limit']);
    }

    /** A new account has no core.conf: it is rendered from the shipped template with a folder provisioning creates. */
    public function testUC03FirstProvisioningWritesTheShippedTemplate(): void
    {
        $this->configure();
        $this->say('UC03', 'first provisioning of a Deluge account', ['download_location', 'move_completed_path', 'daemon_port', 'max_connections_global']);
        $config = $this->config();
        // The shipped template names /home/<user>/dataUnfinished literally; provisioning creates that folder under the home root.
        $this->assertSame('/home/'.$this->username.'/dataUnfinished', $config['download_location']);
        $this->assertTrue(is_dir($this->home().'/dataUnfinished'), 'the default download folder exists');
        $this->assertSame(6200, $config['daemon_port']);
    }

    /** A core.conf damaged by a full disk is rebuilt from the template. */
    public function testUC04DamagedCoreConfigIsRebuilt(): void
    {
        $this->pmssWriteFile($this->corePath(), '{ "file": 1, "format": 1 }{ "download_location": "/home/x/da');
        $this->configure();
        $this->say('UC04', 'core.conf truncated by a full disk', ['download_location', 'daemon_port', 'max_connections_global']);
        $this->assertSame('/home/'.$this->username.'/dataUnfinished', $this->config()['download_location']);
    }

    /** The owner enabled a Deluge plugin in the web UI; configuration re-runs keep it enabled. */
    public function testUC05EnabledPluginSurvivesConfiguration(): void
    {
        $this->seedAccountConfig(['enabled_plugins' => ['Label', 'Scheduler'], 'path_chooser_show_hidden_files' => true]);
        $this->configure();
        $this->say('UC05', 'owner enabled the Label and Scheduler plugins', ['enabled_plugins', 'path_chooser_show_hidden_files']);
        $this->assertSame(['Label', 'Scheduler'], $this->config()['enabled_plugins']);
    }

    /** The daemon port was reassigned: core.conf and hostlist.conf follow the same port. */
    public function testUC06ReassignedDaemonPortReachesCoreAndHostlist(): void
    {
        $this->seedAccountConfig(['daemon_port' => 6200]);
        $this->pmssWriteFile($this->home().'/.delugePort', '6300');
        $this->configure();
        $this->say('UC06', 'daemon port moved to 6300 by the port manager', ['daemon_port']);
        $this->assertSame(6300, $this->config()['daemon_port']);
        $this->assertStringContainsString('6300', $this->hostlist());
    }

    /** Running configuration twice in a row changes nothing the second time. */
    public function testUC07RepeatedRunsAreIdempotent(): void
    {
        $this->seedAccountConfig(['download_location' => '/home/x/mine']);
        $this->configure();
        $first = (string) file_get_contents($this->corePath());
        // Age the file to a fixed old time: a second run that rewrites it, even with identical bytes, moves the mtime to now.
        $this->assertTrue(touch($this->corePath(), 100));
        clearstatcache();
        $mtime = filemtime($this->corePath());
        $this->assertSame(100, $mtime);
        $this->configure();
        clearstatcache();
        $this->say('UC07', 'two configuration runs in a row', ['download_location']);
        $this->assertSame($first, (string) file_get_contents($this->corePath()));
        $this->assertSame($mtime, filemtime($this->corePath()), 'the second run does not rewrite the file');
    }

    /** A symlink planted at core.conf is refused: the file it points to stays untouched. */
    public function testUC08SymlinkedCoreConfigIsRefused(): void
    {
        $victim = $this->home().'/data/not-a-config.txt';
        $this->pmssWriteFile($victim, 'owner data');
        $this->pmssEnsureDir(dirname($this->corePath()));
        symlink($victim, $this->corePath());
        $this->configure();
        $this->say('UC08', 'core.conf replaced by a symlink to an owner file', ['download_location']);
        $this->assertSame('owner data', (string) file_get_contents($victim));
        $this->assertTrue(is_link($this->corePath()));
    }

    /** A core.conf padded past 1 MiB is not read into memory by the root-run configuration: it is replaced. */
    public function testUC09OversizedCoreConfigIsReplacedNotLoaded(): void
    {
        $this->seedAccountConfig(['download_location' => '/home/x/mine', 'padding' => str_repeat('x', 1048576)]);
        $this->configure();
        $this->say('UC09', 'core.conf padded past 1 MiB', ['download_location', 'padding']);
        $config = $this->config();
        $this->assertSame('/home/'.$this->username.'/dataUnfinished', $config['download_location']);
        $this->assertFalse(isset($config['padding']));
    }

    /** An upload limit the owner set without any PMSS cap on the account stays. */
    public function testUC10OwnersUploadLimitStaysWithoutAnAccountCap(): void
    {
        $this->seedAccountConfig(['max_upload_speed' => 750.0, 'max_upload_speed_per_torrent' => 100]);
        $this->configure();
        $this->say('UC10', 'owner-set upload limit and no account cap', ['max_upload_speed', 'max_upload_speed_per_torrent']);
        $config = $this->config();
        $this->assertTrue(750 == $config['max_upload_speed'], 'the owner limit is kept (JSON stores it as 750)');
        $this->assertSame(100, $config['max_upload_speed_per_torrent']);
    }

    /** The hostlist keeps the daemon login in step with auth while core.conf keeps the owner's settings. */
    public function testUC11HostlistFollowsAuthWhileCoreIsKept(): void
    {
        $this->seedAccountConfig(['download_location' => '/home/x/mine']);
        $this->pmssWriteFile($this->home().'/.config/deluge/hostlist.conf', 'stale hostlist with another password');
        $this->configure();
        $this->say('UC11', 'stale hostlist.conf next to a kept core.conf', ['download_location']);
        $this->assertSame('/home/x/mine', $this->config()['download_location']);
        $this->assertStringContainsString('seed', $this->hostlist());
        $this->assertStringNotContainsString('stale hostlist', $this->hostlist());
    }

    private function home(): string { return $this->homeRoot.'/'.$this->username; }

    private function corePath(): string { return $this->home().'/.config/deluge/core.conf'; }

    private function hostlist(): string { return (string) file_get_contents($this->home().'/.config/deluge/hostlist.conf'); }

    private function configure(): void
    {
        \userConfigureDeluge(['name' => $this->username, 'memory' => 4], ['config' => ['scgiPort' => 6200]]);
    }

    /** An account's core.conf as Deluge saves it: the shipped template with the owner's changes on top. */
    private function seedAccountConfig(array $changes): void
    {
        $rendered = \pmssDelugeRenderCoreConfig(['name' => $this->username, 'memory' => 4], 6200, '-1.0');
        $parsed = \pmssDelugeConfigDecode($rendered);
        $this->assertTrue(is_array($parsed), 'the shipped core template is valid Deluge JSON');
        $this->pmssWriteFile($this->corePath(), (string) \pmssDelugeConfigEncode($parsed['meta'], $changes + $parsed['config']));
    }

    private function config(): array
    {
        $parsed = \pmssDelugeConfigDecode((string) file_get_contents($this->corePath()));
        $this->assertTrue(is_array($parsed), 'core.conf is valid Deluge JSON');
        return $parsed['config'];
    }

    /** Transcript lines for acceptance records. */
    private function say(string $id, string $title, array $keys): void
    {
        $out = ['journey: '.$title];
        $raw = (string) file_get_contents($this->corePath());
        $parsed = is_link($this->corePath()) ? null : \pmssDelugeConfigDecode($raw);
        $out[] = 'core.conf: '.(is_link($this->corePath()) ? 'symlink (refused)' : (is_array($parsed) ? 'valid, '.strlen($raw).' bytes' : 'not decodable'));
        foreach ($keys as $key) {
            $value = is_array($parsed) && array_key_exists($key, $parsed['config']) ? json_encode($parsed['config'][$key]) : '(absent)';
            $out[] = $key.' = '.str_replace($this->home(), '$HOME', (string) (strlen($value) > 80 ? substr($value, 0, 40).'...('.strlen($value).' chars)' : $value));
        }
        $out[] = 'hostlist.conf: '.(is_file($this->home().'/.config/deluge/hostlist.conf') ? str_replace("\n", ' ', substr($this->hostlist(), 0, 120)) : '(absent)');
        fwrite(STDOUT, "[CASE $id BEGIN]\n");
        foreach ($out as $line) {
            fwrite(STDOUT, "[CASE $id] $line\n");
        }
        fwrite(STDOUT, "[CASE $id END]\n");
    }
}
