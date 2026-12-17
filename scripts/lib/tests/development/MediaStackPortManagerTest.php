<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/mediaStackPorts.php';
require_once __DIR__.'/../fixtures/TerminateUserFlowTrait.php';

final class MediaStackPortManagerTest extends TestCase
{
    use TerminateUserFlowTrait;

    /** @var string */
    private $home;

    /** @var string */
    private $user;

    public function setUp(): void
    {
        $this->user = 'fixtur01';
        $root = $this->pmssMakeTempDir('pmss-media-stack-ports-');
        $this->home = $root.'/'.$this->user;
        $this->pmssEnsureDir($this->home);
        $this->pmssTrackEnvOverrides(array(
            'PMSS_PORT_MANAGER_DIR' => $this->pmssMakeTempDir('pmss-media-stack-managed-'),
            'PMSS_PORT_MANAGER_LEGACY_DIR' => $this->pmssMakeTempDir('pmss-media-stack-legacy-'),
        ));
    }

    public function testEnsureAdoptsConfiguredIniAndXmlPorts(): void
    {
        $this->pmssWriteFile($this->home.'/.config/sabnzbd/sabnzbd.ini', "port = 23001\n");
        $this->pmssWriteFile($this->home.'/.config/radarr/config.xml', "<Config><Port>23002</Port></Config>\n");

        $ports = \pmssMediaStackPortsEnsure($this->user, $this->home);

        $this->pmssAssertArraySubsetSame(['sabnzbd' => 23001, 'radarr' => 23002], $ports);
        $this->assertSame('23001', file_get_contents($this->home.'/.media-stack-port-sabnzbd'));
        $this->assertSame('23002', file_get_contents($this->home.'/.media-stack-port-radarr'));
    }

    public function testEnsureAssignsDistinctPortsForEverySupportedApp(): void
    {
        $ports = \pmssMediaStackPortsEnsure($this->user, $this->home);

        $this->assertSame(count(\pmssMediaStackPortDefinitions()), count($ports));
        $this->assertSame(count($ports), count(array_unique($ports)));
        foreach ($ports as $app => $port) {
            $this->assertTrue(\pmssNetworkPortInRange($port, \PMSS_PORT_MANAGER_MIN_PORT, \PMSS_PORT_MANAGER_MAX_PORT));
            $this->assertSame((string) $port, file_get_contents($this->home.'/.media-stack-port-'.$app));
        }
    }

    public function testEnsureDoesNotAdoptAnotherManagedServicePort(): void
    {
        $this->pmssWriteFile($this->home.'/.config/radarr/config.xml', "<Config><Port>23003</Port></Config>\n");
        \pmssPortManagerAssignServicePort('fixtur02', 'lighttpd', 23003);

        $ports = \pmssMediaStackPortsEnsure($this->user, $this->home);

        $this->assertTrue(isset($ports['radarr']));
        $this->assertTrue($ports['radarr'] !== 23003);
    }

    public function testEnsureDoesNotAdoptCurrentlyListeningPort(): void
    {
        $this->pmssWriteFile($this->home.'/.config/radarr/config.xml', "<Config><Port>23005</Port></Config>\n");
        $errno = 0;
        $error = '';
        $server = @stream_socket_server(
            'tcp://0.0.0.0:23005',
            $errno,
            $error,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN
        );
        if ($server === false) {
            throw new SkipTest('Port 23005 is unavailable for listener fixture');
        }

        $ports = \pmssMediaStackPortsEnsure($this->user, $this->home);
        fclose($server);

        $this->assertTrue(isset($ports['radarr']));
        $this->assertTrue($ports['radarr'] !== 23005);
    }

    public function testConfiguredPortReaderRejectsOutOfRangeAndSymlinkedFiles(): void
    {
        $definitions = \pmssMediaStackPortDefinitions();
        $config = $this->home.'/.config/radarr/config.xml';
        $this->pmssWriteFile($config, "<Config><Port>65000</Port></Config>\n");
        $this->assertSame(null, \pmssMediaStackConfiguredPortRead($this->home, $definitions['radarr']));

        unlink($config);
        $outside = $this->pmssWriteFile($this->pmssMakeTempFile('pmss-media-stack-outside-'), "<Config><Port>23004</Port></Config>\n");
        $this->pmssCreateSymlinkOrSkip($outside, $config);
        $this->assertSame(null, \pmssMediaStackConfiguredPortRead($this->home, $definitions['radarr']));
    }

    public function testDashboardDefinitionsDoNotReadAccountPortFiles(): void
    {
        $definitions = \pmssMediaStackPortDefinitions();
        $this->pmssWriteFile($this->home.'/.hermes/pmss-dashboard.port', "23004\n");
        $this->assertSame(null, \pmssMediaStackConfiguredPortRead($this->home, $definitions['hermes']));
        $this->assertSame(['path' => '', 'patterns' => []], $definitions['pikkumies-hermes']);
        $this->pmssWriteFile($this->home.'/.mcxPikkumies/pikkumies/local/ui/hermes/dashboard.port', "23005\n");
        $this->assertSame(null, \pmssMediaStackConfiguredPortRead($this->home, $definitions['pikkumies-hermes']));
    }

    public function testTorrentClientDefinitionsAreIndependentPureReservations(): void
    {
        $definitions = \pmssMediaStackPortDefinitions();
        foreach (['qbittorrent', 'qbittorrent-peer', 'transmission', 'transmission-peer'] as $app) {
            $this->assertSame(['path' => '', 'patterns' => []], $definitions[$app]);
            $this->assertSame(null, \pmssMediaStackConfiguredPortRead($this->home, $definitions[$app]));
        }
    }

    public function testEnsureRejectsMismatchedHomeScope(): void
    {
        $this->assertSame(array(), \pmssMediaStackPortsEnsure($this->user, dirname($this->home).'/someone-else'));
    }

    public function testTerminateUserReleasesEveryMediaStackReservation(): void
    {
        // Reserve every app for the account, run each release command the termination flow issues, and expect no reservation to remain.
        $ports = \pmssMediaStackPortsEnsure($this->user, $this->home);
        $held = glob(\pmssPortManagerReservationPath().'/media-stack-*-'.$this->user);
        $this->assertSame(count(\pmssMediaStackPortDefinitions()), count($held), 'Every supported app holds a reservation before termination');
        $flow = $this->pmssRunTerminateFlow(['--confirm', $this->user]);
        $this->assertSame(0, $flow['rc'], $flow['out']);
        $services = [];
        foreach ($flow['steps'] as $step) {
            if (preg_match("~portManager\\.php release '?".$this->user."'? (media-stack-[a-z-]+)\$~", (string) $step[2], $match) === 1) $services[] = $match[1];
        }
        $this->assertTrue(count($services) > 0, 'The termination flow issues release commands');
        foreach ($services as $service) {
            $this->pmssRunRepoPhpScript('scripts/util/portManager.php', ['release', $this->user, $service]);
        }
        $this->assertSame([], glob(\pmssPortManagerReservationPath().'/media-stack-*-'.$this->user), 'Termination leaves no media-stack reservation behind');
    }
}
