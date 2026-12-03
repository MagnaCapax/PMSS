<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/user/deluge.php';

/**
 * Account configuration re-runs userConfigureDeluge() on every package, add-on or Docker change.
 * An existing core.conf must keep the account's own Deluge preferences across those runs.
 */
class DelugeCoreConfigPreservationTest extends TestCase
{
    private $homeRoot = '';
    private $configRoot = '';
    private $username = '';

    protected function setUp(): void
    {
        $this->pmssTrackEnvOverrides([
            'PMSS_SEEDBOX_CONFIG_DIR' => null, 'PMSS_HOME_DIR' => null,
            'PMSS_DRY_RUN' => null, 'PMSS_DELUGE_AUTH_TEMPLATE_PATH' => null,
        ]);
        $this->username = posix_getpwuid(posix_geteuid())['name'];
        $this->pmssAssignTempDirProperty('homeRoot', 'pmss-deluge-keep-home-');
        $this->pmssAssignTempDirProperty('configRoot', 'pmss-deluge-keep-config-');
        putenv('PMSS_HOME_DIR='.$this->homeRoot);
        putenv('PMSS_SEEDBOX_CONFIG_DIR='.$this->configRoot);
        putenv('PMSS_DELUGE_AUTH_TEMPLATE_PATH='.$this->configRoot.'/template.deluge.auth');
        putenv('PMSS_DRY_RUN=1');
        $home = $this->homeRoot.'/'.$this->username;
        @mkdir($home.'/dataUnfinished', 0755, true);
        @mkdir($home.'/.sessionDeluge', 0755, true);
        $this->pmssWriteFile($home.'/.config/deluge/auth', "localclient:seed:10\n");
        $this->pmssWriteFile($home.'/.delugeWebPort', '6201');
        $core = '"daemon_port": ##DAEMONPORT, "max_upload_speed": ##UPLOAD_THROTTLE##, "marker": "template"';
        $this->pmssWriteFiles($this->configRoot, [
            'template.deluge.core.conf' => $core, 'template.deluge.core.nocache.conf' => $core,
            'template.deluge.hostlist.conf' => 'daemon=##DAEMONPORT',
            'template.deluge.web.conf' => 'user=##USER port=##WEBPORT', 'template.deluge.auth' => "localclient:seed:10\n"]);
    }

    private function corePath(): string { return $this->homeRoot.'/'.$this->username.'/.config/deluge/core.conf'; }

    private function configure(): void
    {
        \userConfigureDeluge(['name' => $this->username, 'memory' => 4], ['config' => ['scgiPort' => 6200]]);
    }

    private function decodedConfig(): array
    {
        $parsed = \pmssDelugeConfigDecode((string) file_get_contents($this->corePath()));
        $this->assertTrue(is_array($parsed), 'core.conf is still valid Deluge JSON');
        return $parsed['config'];
    }

    /** Customer preferences survive; the managed keys and the daemon port are re-applied. */
    public function testExistingCoreConfigKeepsCustomerSettingsAndRestoresManagedKeys(): void
    {
        $customer = ['download_location' => '/home/x/data/mine', 'move_completed_path' => '/home/x/data/done',
            'max_connections_per_torrent' => 33, 'max_half_open_connections' => 12, 'max_active_seeding' => 41,
            'enabled_plugins' => ['Label'], 'share_ratio_limit' => 3.5];
        $drifted = ['daemon_port' => 5999, 'max_active_downloading' => 99, 'max_active_limit' => 9999,
            'max_connections_global' => 9000, 'max_upload_slots_global' => 400, 'pre_allocate_storage' => false];
        $this->pmssWriteFile($this->corePath(), (string) \pmssDelugeConfigEncode(['file' => 1, 'format' => 1], $customer + $drifted));

        $this->configure();

        $config = $this->decodedConfig();
        foreach ($customer as $key => $value) {
            $this->assertSame($value, $config[$key], $key.' keeps the account value');
        }
        $expected = array_merge(\pmssDelugeManagedConfigEntries(), ['daemon_port' => 6200]);
        $actual = array_intersect_key($config, $expected);
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
        $this->assertFalse(isset($config['marker']), 'the stock template is not written over an existing config');
    }

    /** A second run over an up-to-date file changes nothing. */
    public function testRepeatedConfigurationIsIdempotent(): void
    {
        $this->pmssWriteFile($this->corePath(), (string) \pmssDelugeConfigEncode(['file' => 1, 'format' => 1],
            ['download_location' => '/home/x/mine', 'daemon_port' => 1, 'max_connections_global' => 1]));
        $this->configure();
        $first = (string) file_get_contents($this->corePath());
        $this->configure();
        $this->assertSame($first, (string) file_get_contents($this->corePath()));
        $this->assertSame('/home/x/mine', $this->decodedConfig()['download_location']);
    }

    /** First provisioning and an undecodable file still get the rendered template. */
    public function testMissingOrUndecodableCoreConfigGetsTheTemplate(): void
    {
        $this->configure();
        $this->assertStringContainsString('"daemon_port": 6200', (string) file_get_contents($this->corePath()));
        $this->assertStringContainsString('"marker": "template"', (string) file_get_contents($this->corePath()));

        $this->pmssWriteFile($this->corePath(), 'not a deluge config');
        $this->configure();
        $this->assertStringContainsString('"marker": "template"', (string) file_get_contents($this->corePath()));

        // A config past 1 MiB is not read into memory as root; it is replaced like an undecodable one.
        $this->pmssWriteFile($this->corePath(), (string) \pmssDelugeConfigEncode(['file' => 1, 'format' => 1],
            ['download_location' => '/home/x/mine', 'padding' => str_repeat('x', 1048576)]));
        $this->configure();
        $this->assertStringContainsString('"marker": "template"', (string) file_get_contents($this->corePath()));
    }

    /** The default download folder named by both shipped core templates is a folder provisioning creates. */
    public function testShippedCoreTemplatesNameTheFolderProvisioningCreates(): void
    {
        putenv('PMSS_SEEDBOX_CONFIG_DIR='.$this->pmssRepoPath('etc/seedbox/config'));
        foreach ([11, 12] as $version) {
            $config = \pmssDelugeRenderCoreConfig(['name' => 'fixtur01', 'memory' => 4], 6000, '-1.0', ['version' => $version]);
            $this->assertStringContainsString('"download_location": "/home/fixtur01/dataUnfinished"', $config, 'Debian '.$version);
            $this->pmssAssertStringNotContainsString('.delugeUnfinished', $config);
        }
    }
}
