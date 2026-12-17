<?php
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/rtorrentConfig.php';
require_once dirname(__DIR__, 2).'/rtorrentPortReservationsReconcile.php';

class rtorrentConfigCreateConfigTest extends TestCase
{
    /** A config directory without a localnet file, so a host's own file never changes what createConfig renders. */
    private function configDirWithoutLocalnet(): string
    {
        $dir = $this->pmssMakeTempDir('pmss-rtorrent-config-');
        $this->pmssTrackEnvOverrides(['PMSS_SEEDBOX_CONFIG_DIR' => $dir]);
        return $dir;
    }

    public function testCreateConfigRendersTemplateReplacements(): void
    {
        $configDir = $this->configDirWithoutLocalnet();

        $resourceConfig = [
            'ramBlock' => 250,
            'peers' => [
                'minimum' => 6,
                'maximum' => 32,
            ],
            'uploadSlots' => 7,
        ];

        $template = implode("\n", [
            'min=##minimumPeers',
            'max=##maximumPeers',
            'usg=##uploadSlotsGlobal',
            'us=##uploadSlots',
            '##uploadThrottleLine',
            'scgi=##scgiPort',
            'pex=##pex',
            'dhtmode=##dht',
            'mem=##memoryMax',
            '',
        ]);

        $cfg = new \rtorrentConfig($resourceConfig, $template);
        $input = [
            'ram'        => 1000,
            'scgiPort'   => 5000,
            'pex'        => 'auto',
            'dht'        => 'yes',
            'uploadThrottle' => 1234,
        ];

        $result = $cfg->createConfig($input);
        $this->assertTrue(is_array($result));
        $this->assertTrue(isset($result['configFile']));
        $this->assertTrue(isset($result['config']));

        // Freeze the public render result instead of repeating its sizing formula.
        $expected = "min=24\nmax=128\nusg=168\nus=28\nthrottle.global_up.max_rate.set_kb = 1234\n"
            ."scgi=5000\npex=auto\ndhtmode=yes\nmem=750M\n";

        $this->assertEquals($expected, (string) $result['configFile']);
        $this->assertEquals($input, $result['config']);

        foreach ([0, null] as $throttle) {
            $withoutCap = $input;
            if ($throttle === null) {
                unset($withoutCap['uploadThrottle']);
            } else {
                $withoutCap['uploadThrottle'] = $throttle;
            }
            $this->assertSame(str_replace('throttle.global_up.max_rate.set_kb = 1234', '', $expected), $cfg->createConfig($withoutCap)['configFile']);
        }

        $defaults = new \rtorrentConfig(['custom' => true], "min=##minimumPeers\nmax=##maximumPeers\nus=##uploadSlots\nusg=##uploadSlotsGlobal\n");
        $defaultResult = $defaults->createConfig($input);
        $this->assertEquals("min=24\nmax=128\nus=28\nusg=168\n", $defaultResult['configFile']);

        // A localnet file in the config directory adds the filter line at the end and changes nothing else.
        $this->pmssWriteFile($configDir.'/localnet', "fixture\n");
        $this->assertSame($expected."\n".PMSS_RTORRENT_LOCALNET, $cfg->createConfig($input)['configFile']);
    }

    public function testCreateConfigDoesNotRenderUnsupportedPortTokens(): void
    {
        $this->configDirWithoutLocalnet();
        $cfg = new \rtorrentConfig([
            'ramBlock' => 250,
            'peers' => ['minimum' => 1, 'maximum' => 2],
            'uploadSlots' => 1,
        ], "scgi=##scgiPort\ndht=##dhtPort\nlisten=##listenPort\n");

        $result = $cfg->createConfig(['ram' => 500, 'scgiPort' => 5000, 'dht' => 'auto', 'pex' => 'auto']);
        // The supported ##dht token still replaces its prefix in ##dhtPort.
        $this->assertSame("scgi=5000\ndht=autoPort\nlisten=##listenPort\n", $result['configFile']);
        $this->assertFalse(isset($result['config']['dhtPort']));
        $this->assertFalse(isset($result['config']['listenPort']));
    }

    public function testReservationSourcesKeepOnlyScgiOwnership(): void
    {
        $payload = ['rtorrentPort' => 4001, 'rtorrentDhtPort' => 24001, 'rtorrentListenPort' => 44001];
        $this->assertSame(
            ['ports' => ['scgi' => [4001 => true]], 'uncertain' => []],
            \pmssRtorrentPortReservationPayloadSource($payload)
        );
        $this->assertSame(
            ['ports' => [], 'uncertain' => ['scgi' => true]],
            \pmssRtorrentPortReservationPayloadSource(array_replace($payload, ['rtorrentPort' => 'invalid']))
        );

        $path = $this->pmssWriteFile(
            $this->pmssMakeTempFile('pmss-rtorrent-source-'),
            " \t\r\n # scgi_port = 4003\r\n0\n / scgi_port = 4004\n\tnetwork.scgi.open_port = 127.0.0.1:4002 \r\ndht.port.set = invalid\nnetwork.port_range.set = 44001-44001\nmalformed\nextra = ignored = value\n"
        );
        $this->assertSame(
            ['ports' => ['scgi' => [4002 => true]], 'uncertain' => []],
            \pmssRtorrentPortReservationConfigSource($path)
        );
        $config = new \rtorrentConfig(['custom' => true], 'unused');
        $this->assertSame(['network.scgi.open_port' => '127.0.0.1:4002', 'dht.port.set' => 'invalid', 'network.port_range.set' => '44001-44001'], $config->readConfig($path));
    }

    public function testCreateConfigAppliesMemoryHeadroomGuardrails(): void
    {
        $this->configDirWithoutLocalnet();

        $resourceConfig = [
            'ramBlock' => 250,
            'peers' => [
                'minimum' => 1,
                'maximum' => 2,
            ],
            'uploadSlots' => 1,
        ];
        $template = "mem=##memoryMax\n";
        $cfg = new \rtorrentConfig($resourceConfig, $template);

        $base = [
            'scgiPort'   => 5000,
            'pex'        => 'auto',
            'dht'        => 'yes',
        ];

        $cases = [
            ['ram' => -1,   'expected' => 170],
            ['ram' => 0,    'expected' => 170],
            ['ram' => 250,  'expected' => 170],
            ['ram' => 420,  'expected' => 170],
            ['ram' => 421,  'expected' => 171],
            ['ram' => 500,  'expected' => 250],
            ['ram' => 1000, 'expected' => 750],
            ['ram' => 2000, 'expected' => 1500],
            ['ram' => 3999, 'expected' => 3000],
            ['ram' => 4000, 'expected' => 3000],
            ['ram' => 4001, 'expected' => 3001],
            ['ram' => 8000, 'expected' => 7000],
        ];

        foreach ($cases as $case) {
            $input = $base;
            $input['ram'] = $case['ram'];
            $result = $cfg->createConfig($input);
            $this->assertEquals(
                'mem='.$case['expected'].'M'."\n",
                (string) $result['configFile'],
                'Unexpected pieces.memory.max for ram '.$case['ram']
            );
        }
    }

    public function testCreateConfigReservesOnlyMissingScgiPort(): void
    {
        $this->configDirWithoutLocalnet();

        $cfg = new class([
            'ramBlock' => 250,
            'peers' => ['minimum' => 1, 'maximum' => 2],
            'uploadSlots' => 1,
        ], "scgi=##scgiPort\n") extends \rtorrentConfig {
            public $reservedTypes = [];

            protected function _configPortPrivate($type, $rangeStart = 2000, $rangeEnd = 65000)
            {
                $this->reservedTypes[] = $type;
                return 4001;
            }
        };

        $result = $cfg->createConfig([
            'ram' => 500,
            'scgiPort' => 0,
            'dhtPort' => '',
            'listenPort' => null,
            'pex' => 'auto',
            'dht' => 'yes',
        ]);

        $this->assertEquals([], $cfg->reservedTypes);
        $this->assertEquals("scgi=0\n", (string) $result['configFile']);
        $this->pmssAssertArraySubsetSame(['dhtPort' => '', 'listenPort' => null], $result['config']);
    }

    public function testCreateConfigKeepsRenderingSilent(): void
    {
        $this->configDirWithoutLocalnet();
        $cfg = new \rtorrentConfig([
            'ramBlock' => 250,
            'peers' => ['minimum' => 1, 'maximum' => 2],
            'uploadSlots' => 1,
        ], "mem=##memoryMax\n");

        list($result, $output) = $this->pmssCaptureStdout(function () use ($cfg): array {
            return $cfg->createConfig([
                'ram' => 500,
                'scgiPort' => 5000,
                'pex' => 'auto',
                'dht' => 'yes',
            ]);
        });

        $this->assertEquals('', $output);
        $this->assertEquals("mem=250M\n", (string) $result['configFile']);
    }

    public function testWriteConfigUsesValidatedHomeRoot(): void
    {
        $homeRoot = $this->pmssMakeTrackedHomeRoot('pmss-rtorrent-home-');
        $this->pmssEnsureDir($this->pmssUserHomePath($homeRoot, 'dummy'));
        $cfg = $this->rtorrentConfigFixture();
        $content = "directory.default.set = /home/dummy/data\n";

        $this->assertTrue($cfg->writeConfig('dummy', $content));
        $path = $this->pmssUserHomePath($homeRoot, 'dummy', '.rtorrent.rc');
        $this->assertEquals($content, (string) file_get_contents($path));
        $this->assertEquals(['directory.default.set' => '/home/dummy/data'], $cfg->readUserConfig('dummy'));
        $this->assertSame(null, $cfg->idempotentConfig('dummy', $content));
        $this->assertTrue($cfg->idempotentConfig('dummy', "directory.default.set = /home/dummy/other\n"));
    }

    public function testWriteConfigRejectsUnsafeUsernames(): void
    {
        $this->pmssMakeTrackedHomeRoot('pmss-rtorrent-home-');
        $cfg = $this->rtorrentConfigFixture();

        foreach (['BadName', '../root', 'user/name', 'dummy;rm'] as $username) {
            $this->assertThrows(\InvalidArgumentException::class, static function () use ($cfg, $username): void {
                $cfg->writeConfig($username, "x = y\n");
            }, 'valid PMSS username');
        }
    }

    public function testWriteConfigRefusesMissingOrSymlinkedHome(): void
    {
        $homeRoot = $this->pmssMakeTrackedHomeRoot('pmss-rtorrent-home-');
        $cfg = $this->rtorrentConfigFixture();

        $this->assertFalse($cfg->writeConfig('dummy', "x = y\n"));

        $target = $this->pmssMakeTempDir('pmss-rtorrent-target-');
        $this->pmssCreateSymlinkOrSkip($target, $this->pmssUserHomePath($homeRoot, 'dummy'));
        $this->assertFalse($cfg->writeConfig('dummy', "x = y\n"));
        $this->assertFalse(file_exists($target.'/.rtorrent.rc'));
    }

    public function testWriteConfigPreservesExistingModeAndRefusesLinkedTarget(): void
    {
        $homeRoot = $this->pmssMakeTrackedHomeRoot('pmss-rtorrent-write-');
        $home = $this->pmssUserHomePath($homeRoot, 'dummy');
        $this->pmssEnsureDir($home);
        $path = $home.'/.rtorrent.rc';
        $this->pmssWriteFile($path, "prior\n");
        chmod($path, 0640);
        $cfg = $this->rtorrentConfigFixture();

        $this->assertTrue($cfg->writeConfig('dummy', "complete\n"));
        $this->assertSame("complete\n", (string) file_get_contents($path));
        $this->assertSame(0640, fileperms($path) & 0777);

        unlink($path);
        $target = $this->pmssWriteFile($homeRoot.'/outside', 'keep');
        $this->assertTrue(symlink($target, $path));
        $this->assertFalse($cfg->writeConfig('dummy', "new\n"));
        $this->assertSame('keep', (string) file_get_contents($target));
    }

    public function testMigrateLegacyLocalnetLineWrapsOnlyTheTrailingLegacyLine(): void
    {
        $homeRoot = $this->pmssMakeTrackedHomeRoot('pmss-rtorrent-localnet-');
        $home = $this->pmssUserHomePath($homeRoot, 'dummy');
        $this->pmssEnsureDir($home);
        $path = $home.'/.rtorrent.rc';
        $cfg = $this->rtorrentConfigFixture();
        $wrapped = "catch = {\"ipv4_filter.load=/etc/seedbox/config/localnet,preferred\"}";

        // A config rendered before the catch wrapper, with and without a trailing newline.
        foreach (["", "\n"] as $tail) {
            $this->pmssWriteFile($path, "a = b\nipv4_filter.load = /etc/seedbox/config/localnet, preferred".$tail);
            $this->assertTrue($cfg->migrateLegacyLocalnetLine('dummy'));
            $this->assertSame("a = b\n".$wrapped.$tail, (string) file_get_contents($path));
            $this->assertSame(null, $cfg->migrateLegacyLocalnetLine('dummy'));
        }

        // Anything else is left as it is.
        $this->pmssWriteFile($path, "ipv4_filter.load = /etc/seedbox/config/localnet, preferred\nc = d\n");
        $this->assertSame(null, $cfg->migrateLegacyLocalnetLine('dummy'));
        unlink($path);
        $this->assertSame(null, $cfg->migrateLegacyLocalnetLine('dummy'));
    }

    public function testMigrateLegacyEncodingLinePreservesConfigAndMetadata(): void
    {
        $homeRoot = $this->pmssMakeTrackedHomeRoot('pmss-rtorrent-encoding-');
        $home = $this->pmssEnsureDir($this->pmssUserHomePath($homeRoot, 'dummy'));
        $path = $home.'/.rtorrent.rc';
        $custom = $this->pmssWriteFile($home.'/.rtorrent.rc.custom', "# customer overrides\n");
        $cfg = $this->rtorrentConfigFixture();
        $guard = 'branch = ((equal, ((system.client_version)), ((cat, "0.9.8")))), '
            .'((encoding.add, utf8)), ((network.bind_address.set, "0.0.0.0"))';
        // ADR 0114: the template binds IPv4 for every build; the encoding migration still emits the old guard, which the
        // per-user IPv4 rewrite (pmssRtorrentConfigIpv4Replace) converts in the same update run.
        $ipv4Block = 'branch = ((equal, ((system.client_version)), ((cat, "0.9.8")))), ((encoding.add, utf8)), ((cat))'
            ."\nnetwork.bind_address.set = 0.0.0.0\ncatch = {\"network.block.ipv6.set=yes\"}";
        $template = $this->pmssReadRepoFile('etc/seedbox/config/template.rtorrent.rc');
        $this->assertStringContainsString("\n".$ipv4Block."\n", $template);
        $this->assertSame($ipv4Block, pmssRtorrentConfigIpv4Replace($guard));

        // Cover first/last lines, duplicate directives, CRLF, and a full legacy template.
        foreach ([
            'encoding.add = utf8',
            "encoding.add = utf8\n",
            "network.scgi.open_port = 127.0.0.1:4100\nencoding.add = utf8\ntry_import = .rtorrent.rc.custom\n",
            "# retain\r\nencoding.add = utf8\r\ntry_import = .rtorrent.rc.custom\r\n",
            "encoding.add = utf8\nencoding.add = utf8\n",
            str_replace($ipv4Block, 'encoding.add = utf8', $template),
        ] as $legacy) {
            $this->pmssWriteFile($path, $legacy);
            chmod($path, 0640);
            $before = stat($path);
            $this->assertTrue($cfg->migrateLegacyEncodingLine('dummy'));
            $this->assertSame(str_replace('encoding.add = utf8', $guard, $legacy), file_get_contents($path));
            clearstatcache(true, $path);
            $after = stat($path);
            foreach (['mode', 'uid', 'gid'] as $field) $this->assertSame($before[$field], $after[$field]);
            $this->assertSame(null, $cfg->migrateLegacyEncodingLine('dummy'));
            $this->assertSame($after['ino'], stat($path)['ino'], 'A converged config must not be rewritten');
        }
        $this->assertSame("# customer overrides\n", file_get_contents($custom));

        foreach (['', $template, "# encoding.add = utf8\n", "encoding.add = utf8-extra\n",
            " encoding.add = utf8\n", "encoding.add = utf8 # edited\n", 'catch = {"encoding.add=utf8"}'] as $current) {
            $this->pmssWriteFile($path, $current);
            $this->assertSame(null, $cfg->migrateLegacyEncodingLine('dummy'));
            $this->assertSame($current, file_get_contents($path));
        }
    }

    public function testMigrateLegacyEncodingLineRefusesMissingAndLinkedTargets(): void
    {
        $homeRoot = $this->pmssMakeTrackedHomeRoot('pmss-rtorrent-encoding-path-');
        $home = $this->pmssEnsureDir($this->pmssUserHomePath($homeRoot, 'dummy'));
        $path = $home.'/.rtorrent.rc';
        $cfg = $this->rtorrentConfigFixture();
        $this->assertSame(null, $cfg->migrateLegacyEncodingLine('dummy'));
        $this->assertFalse(file_exists($path));
        $outside = $this->pmssWriteFile($homeRoot.'/outside', "encoding.add = utf8\n");
        $this->pmssCreateSymlinkOrSkip($outside, $path);
        $this->assertSame(null, $cfg->migrateLegacyEncodingLine('dummy'));
        $this->assertSame("encoding.add = utf8\n", file_get_contents($outside));
        $this->assertTrue(is_link($path));
        $this->assertThrows(\InvalidArgumentException::class, static function () use ($cfg): void {
            $cfg->migrateLegacyEncodingLine('../outside');
        }, 'valid PMSS username');
    }

    public function testPortReservationRejectsUnsafeTypeBeforeFilesystemTouch(): void
    {
        $portRoot = $this->pmssMakeTempPath('pmss-rtorrent-ports-');
        $cfg = $this->rtorrentPortReservationFixture($portRoot);

        foreach (['', '../scgi', 'scgi/evil', 'Scgi', str_repeat('a', 33)] as $type) {
            $this->assertThrows(\InvalidArgumentException::class, static function () use ($cfg, $type): void {
                $cfg->reservePrivatePort($type, 4000, 4001);
            }, 'reservation type');
        }

        $this->assertFalse(file_exists($portRoot), 'unsafe types must not create reservation directories');
    }

    public function testPortReservationRejectsInvalidRangesBeforeFilesystemTouch(): void
    {
        $portRoot = $this->pmssMakeTempPath('pmss-rtorrent-ports-');
        $cfg = $this->rtorrentPortReservationFixture($portRoot);
        $cases = [
            [0, 1],
            [1, 0],
            [65536, 65537],
            ['abc', 4000],
            [4000, 'abc'],
        ];

        foreach ($cases as $case) {
            $this->assertThrows(\InvalidArgumentException::class, static function () use ($cfg, $case): void {
                $cfg->reservePrivatePort('scgi', $case[0], $case[1]);
            }, 'reservation range');
        }

        $this->assertFalse(file_exists($portRoot), 'invalid ranges must not create reservation directories');
    }

    public function testPortReservationRejectsUnsafeDirectoryBeforeFilesystemTouch(): void
    {
        $root = $this->pmssMakeTempDir('pmss-rtorrent-paths-');
        $target = $this->pmssEnsureDir($root.'/target', 0700);
        $link = $root.'/linked';
        $this->pmssCreateSymlinkOrSkip($target, $link);
        $this->pmssWriteRelativeFile($root, 'occupied', 'preserved');

        foreach (['relative', $root.'/../other', $root."/nul\0byte", $link, $root.'/occupied'] as $base) {
            $this->assertThrows(\InvalidArgumentException::class, static function () use ($base): void {
                \pmssRtorrentPortReserve($base, 'scgi', 4000, 4000);
            }, 'reservation directory');
        }

        $this->assertFalse(file_exists($target.'/scgi'));
        $this->assertFalse(file_exists($root.'/other'));
        $this->assertSame('preserved', file_get_contents($root.'/occupied'));
    }

    public function testPortReservationSkipsOccupiedFilesAndCreatesExclusiveReservation(): void
    {
        $portRoot = $this->pmssMakeTempDir('pmss-rtorrent-ports-');
        // Every slot of the range but the last is taken: the free one is the only answer, whether the random picks find it or the scan does.
        for ($slot = 4000; $slot < 5999; $slot++) {
            $this->pmssWriteRelativeFile($portRoot, 'scgi/'.$slot, '');
        }
        $cfg = $this->rtorrentPortReservationFixture($portRoot);

        $port = $cfg->reservePrivatePort('scgi', 4000, 5999);

        $this->assertEquals(5999, $port);
        $this->assertTrue(is_file($portRoot.'/scgi/5999'), 'expected reservation file to be created');
        $this->assertFalse(is_link($portRoot.'/scgi/5999'), 'reservation file must not be a symlink');
    }

    public function testPortReservationRefusesExhaustedOrSymlinkedRange(): void
    {
        $portRoot = $this->pmssMakeTempDir('pmss-rtorrent-ports-');
        $this->pmssWriteFiles($portRoot, ['scgi/4000' => '', 'scgi/4001' => '']);
        $cfg = $this->rtorrentPortReservationFixture($portRoot);

        $this->assertThrowsRuntime(static function () use ($cfg): void {
            $cfg->reservePrivatePort('scgi', 4000, 4001);
        }, 'No available rTorrent scgi port reservation slots');

        $this->pmssCreateSymlinkOrSkip($portRoot.'/missing', $portRoot.'/scgi/4002');

        $this->assertThrowsRuntime(static function () use ($cfg): void {
            $cfg->reservePrivatePort('scgi', 4002, 4002);
        }, 'No available rTorrent scgi port reservation slots');
        $this->assertTrue(is_link($portRoot.'/scgi/4002'), 'dangling symlink should remain untouched');
    }

    public function testCreateConfigFailedScgiReservationCreatesNoMarkers(): void
    {
        $portRoot = $this->pmssMakeTempDir('pmss-rtorrent-transaction-');
        $cfg = $this->rtorrentTransactionalFixture($portRoot, 'scgi');
        $this->assertThrowsRuntime(static function () use ($cfg): void {
            $cfg->createConfig(['ram' => 500, 'pex' => 'auto', 'dht' => 'auto']);
        }, 'forced scgi reservation failure');
        $this->assertFalse(file_exists($portRoot.'/scgi/4000'));
        $this->assertFalse(is_dir($portRoot.'/dht'));
        $this->assertFalse(is_dir($portRoot.'/listen'));
    }

    public function testCreateConfigKeepsSuccessfulTransactionalReservations(): void
    {
        $this->configDirWithoutLocalnet();
        $portRoot = $this->pmssMakeTempDir('pmss-rtorrent-transaction-');
        $cfg = $this->rtorrentTransactionalFixture($portRoot, null);

        $result = $cfg->createConfig(['ram' => 500, 'pex' => 'auto', 'dht' => 'auto']);

        $this->assertEquals(4000, $result['config']['scgiPort']);
        $this->assertTrue(is_file($portRoot.'/scgi/4000'));
        $this->assertFalse(isset($result['config']['dhtPort']));
        $this->assertFalse(isset($result['config']['listenPort']));
        $this->assertFalse(is_dir($portRoot.'/dht'));
        $this->assertFalse(is_dir($portRoot.'/listen'));
    }

    public function testCreateConfigIgnoresFullUnusedPortPools(): void
    {
        $portRoot = $this->pmssMakeTempDir('pmss-rtorrent-full-ports-');
        // Old dht and listen markers stay as they are; nothing reserves from those pools any more.
        foreach (['dht' => 24001, 'listen' => 44001] as $type => $first) {
            $this->pmssEnsureDir($portRoot.'/'.$type);
            for ($port = $first; $port < $first + 50; $port++) {
                $this->pmssWriteRelativeFile($portRoot, $type.'/'.$port, '');
            }
        }
        $cfg = $this->rtorrentPortReservationFixture($portRoot);

        $result = $cfg->createConfig(['ram' => 500, 'pex' => 'auto', 'dht' => 'auto']);

        $this->assertTrue(is_file($portRoot.'/scgi/'.$result['config']['scgiPort']));
        $this->assertSame(1, count(glob($portRoot.'/scgi/*')));
        $this->assertFalse(isset($result['config']['dhtPort']));
        $this->assertFalse(isset($result['config']['listenPort']));
        $this->assertSame(50, count(glob($portRoot.'/dht/*')));
        $this->assertSame(50, count(glob($portRoot.'/listen/*')));
    }

    public function testReservationReusableKeepsOnlyStoredPortsWithLiveMarkers(): void
    {
        $portRoot = $this->pmssMakeTempDir('pmss-rtorrent-reuse-');
        foreach (['scgi/4100', 'dht/24100', 'listen/44100'] as $relative) {
            $this->pmssWriteFile($portRoot.'/'.$relative, '');
        }
        $stored = ['rtorrentPort' => 4100, 'rtorrentDhtPort' => '24100', 'rtorrentListenPort' => 44100];

        // Legacy dht/listen values and markers do not affect scgi reuse.
        $this->assertEquals(['scgiPort' => 4100], \pmssRtorrentPortReservationReusable($stored, $portRoot));

        // Legacy marker removal cannot change scgi reuse.
        @unlink($portRoot.'/dht/24100');
        $this->assertEquals(['scgiPort' => 4100], \pmssRtorrentPortReservationReusable($stored, $portRoot));

        // New account (payload default rtorrentPort 0), missing keys, malformed and out-of-range values: nothing kept.
        $this->assertEquals([], \pmssRtorrentPortReservationReusable(['rtorrentPort' => 0], $portRoot));
        $this->assertEquals([], \pmssRtorrentPortReservationReusable([], $portRoot));
        $this->assertEquals([], \pmssRtorrentPortReservationReusable(['rtorrentPort' => '41x0', 'rtorrentListenPort' => [44100]], $portRoot));
        $this->pmssWriteFile($portRoot.'/scgi/24100', '');
        $this->assertEquals([], \pmssRtorrentPortReservationReusable(['rtorrentPort' => 24100, 'rtorrentListenPort' => 4100], $portRoot));

        // A directory or symlink in the marker slot is not a reservation.
        @mkdir($portRoot.'/scgi/4200', 0755, true);
        $this->assertEquals([], \pmssRtorrentPortReservationReusable(['rtorrentPort' => 4200], $portRoot));
        $this->assertEquals([], \pmssRtorrentPortReservationReusable(['rtorrentListenPort' => 44100], $portRoot));

        // An ordinary marker reached through a symlinked namespace is not ours.
        $otherRoot = $this->pmssMakeTempDir('pmss-rtorrent-other-');
        $redirectedRoot = $this->pmssMakeTempDir('pmss-rtorrent-redirected-');
        $this->pmssWriteFile($otherRoot.'/4100', '');
        $this->assertTrue(symlink($otherRoot, $redirectedRoot.'/scgi'));
        $this->assertEquals([], \pmssRtorrentPortReservationReusable($stored, $redirectedRoot));
    }

    public function testCreateConfigReconfigureKeepsReservedPortsWithoutNewMarkers(): void
    {
        $this->configDirWithoutLocalnet();
        $portRoot = $this->pmssMakeTempDir('pmss-rtorrent-reconfigure-');
        $cfg = $this->rtorrentTransactionalFixture($portRoot, null);
        $first = $cfg->createConfig(['ram' => 500, 'pex' => 'auto', 'dht' => 'auto']);
        $stored = [
            'rtorrentPort' => $first['config']['scgiPort'],
            'rtorrentDhtPort' => 24100,
            'rtorrentListenPort' => 44100,
        ];

        $again = $cfg->createConfig(\pmssRtorrentPortReservationReusable($stored, $portRoot) + ['ram' => 1000, 'pex' => 'auto', 'dht' => 'auto']);

        $this->assertEquals($first['config']['scgiPort'], $again['config']['scgiPort']);
        $this->assertFalse(isset($again['config']['dhtPort']));
        $this->assertFalse(isset($again['config']['listenPort']));
        $this->assertEquals(1, count(glob($portRoot.'/scgi/*')), 'reconfigure must not reserve a second scgi marker');
        $this->assertFalse(is_dir($portRoot.'/dht'));
        $this->assertFalse(is_dir($portRoot.'/listen'));
    }

    public function testReservationReconcilerKeepsReferencesRecentAndUnsafeMarkers(): void
    {
        $fixture = $this->rtorrentReconcileFixture();
        $this->pmssWriteFile($fixture['configRoot'].'/users/dummy.json', json_encode([
            'rtorrentPort' => 4000,
            'rtorrentDhtPort' => 24001,
            'rtorrentListenPort' => 44001,
        ]));
        $this->pmssWriteFile($fixture['homeRoot'].'/dummy/.rtorrent.rc', "network.scgi.open_port = 127.0.0.1:4001\ndht.port.set = 24002\nnetwork.port_range.set = 44002-44002\n");
        foreach ([
            'scgi/4000', 'scgi/4001', 'scgi/4002', 'scgi/4003',
            'dht/24001', 'dht/24002', 'listen/44001', 'listen/44002',
        ] as $relative) {
            $this->pmssWriteFile($fixture['portsBase'].'/'.$relative, '');
            @touch($fixture['portsBase'].'/'.$relative, 1000);
        }
        @touch($fixture['portsBase'].'/scgi/4003', 9900);
        $this->pmssCreateSymlinkOrSkip($fixture['portsBase'].'/missing', $fixture['portsBase'].'/scgi/4004');

        $result = \pmssRtorrentPortReservationsReconcile(
            ['dummy'],
            $fixture['homeRoot'],
            $fixture['configRoot'],
            $fixture['portsBase'],
            10000,
            3600,
            $fixture['lockPath']
        );

        $this->pmssAssertArraySubsetSame(['status' => 'ok', 'removed' => 1], $result);
        $this->assertFalse(file_exists($fixture['portsBase'].'/scgi/4002'), 'old unreferenced marker must be reclaimed');
        $this->assertTrue(is_file($fixture['portsBase'].'/scgi/4003'), 'recent marker must survive publication grace');
        $this->assertTrue(is_link($fixture['portsBase'].'/scgi/4004'), 'unsafe marker must remain untouched');
        $this->assertTrue(is_file($fixture['portsBase'].'/dht/24001'), 'legacy markers must remain inert');
        $this->assertTrue(is_file($fixture['portsBase'].'/dht/24002'));
        $this->assertTrue(is_file($fixture['portsBase'].'/listen/44001'));
        $this->assertTrue(is_file($fixture['portsBase'].'/listen/44002'));
    }

    public function testReservationReconcilerIgnoresLegacyPortsAndStaticRange(): void
    {
        $fixture = $this->rtorrentReconcileFixture();
        $this->pmssWriteFile($fixture['configRoot'].'/users/dummy.json', json_encode([
            'rtorrentPort' => 4000,
            'rtorrentDhtPort' => 'invalid',
            'rtorrentListenPort' => 'invalid',
        ]));
        $this->pmssWriteFile($fixture['homeRoot'].'/dummy/.rtorrent.rc', "network.scgi.open_port = 127.0.0.1:4000\ndht.port.set = invalid\nnetwork.port_range.set = 50000-60000\n");
        $this->pmssWriteFile($fixture['portsBase'].'/dht/24001', '');
        $this->pmssWriteFile($fixture['portsBase'].'/listen/44001', '');
        @touch($fixture['portsBase'].'/dht/24001', 1000);
        @touch($fixture['portsBase'].'/listen/44001', 1000);

        $result = \pmssRtorrentPortReservationsReconcile(
            ['dummy'], $fixture['homeRoot'], $fixture['configRoot'], $fixture['portsBase'], 10000, 3600, $fixture['lockPath']
        );

        $this->pmssAssertArraySubsetSame(['status' => 'ok', 'reason' => '', 'removed' => 0], $result);
        $this->assertTrue(is_file($fixture['portsBase'].'/dht/24001'));
        $this->assertTrue(is_file($fixture['portsBase'].'/listen/44001'));
    }

    public function testReservationReconcilerSkipsMalformedStoredConfig(): void
    {
        $fixture = $this->rtorrentReconcileFixture();
        $this->pmssWriteFile($fixture['configRoot'].'/users/dummy.json', '{malformed');
        $this->pmssWriteFile($fixture['homeRoot'].'/dummy/.rtorrent.rc', "network.scgi.open_port = 127.0.0.1:4000\ndht.port.set = 24001\nnetwork.port_range.set = 44001-44001\n");
        $this->pmssWriteFile($fixture['portsBase'].'/scgi/4002', '');
        @touch($fixture['portsBase'].'/scgi/4002', 1000);

        $result = \pmssRtorrentPortReservationsReconcile(
            ['dummy'], $fixture['homeRoot'], $fixture['configRoot'], $fixture['portsBase'], 10000, 3600, $fixture['lockPath']
        );

        $this->pmssAssertArraySubsetSame(['status' => 'skipped', 'reason' => 'uncertain_scgi_ownership'], $result);
        $this->assertTrue(is_file($fixture['portsBase'].'/scgi/4002'));
    }

    public function testReservationReconcilerSkipsWhenItsLockIsBusy(): void
    {
        $fixture = $this->rtorrentReconcileFixture();
        $this->pmssWriteFile($fixture['portsBase'].'/scgi/4002', '');
        $busy = false;
        $lock = \pmssLockFileAcquire($fixture['lockPath'], false, 'c', true, true, $busy);
        $this->assertTrue(is_resource($lock));
        try {
            $result = \pmssRtorrentPortReservationsReconcile(
                [], $fixture['homeRoot'], $fixture['configRoot'], $fixture['portsBase'], 10000, 0, $fixture['lockPath']
            );
            $this->pmssAssertArraySubsetSame(['status' => 'skipped', 'reason' => 'lock_busy'], $result);
            $this->assertTrue(is_file($fixture['portsBase'].'/scgi/4002'));
        } finally {
            \pmssLockHandleRelease($lock);
        }
    }

    public function testReservationReconcilerIsScheduledByRootCron(): void
    {
        $this->pmssAssertRepoFileContainsString(
            'etc/seedbox/config/root.cron',
            '/scripts/cron/rtorrentPortReservationsReconcile.php',
            'root.cron should schedule legacy rTorrent reservation reconciliation'
        );
    }

    private function rtorrentConfigFixture(): \rtorrentConfig
    {
        return new \rtorrentConfig([
            'ramBlock' => 250,
            'peers' => ['minimum' => 1, 'maximum' => 2],
            'uploadSlots' => 1,
        ], "mem=##memoryMax\n");
    }

    private function rtorrentPortReservationFixture(string $portRoot)
    {
        return new class($portRoot, [
            'ramBlock' => 250,
            'peers' => ['minimum' => 1, 'maximum' => 2],
            'uploadSlots' => 1,
        ], "mem=##memoryMax\n") extends \rtorrentConfig {
            private $portRoot;

            public function __construct(string $portRoot, array $resourceConfig, string $template)
            {
                $this->portRoot = $portRoot;
                parent::__construct($resourceConfig, $template);
            }

            protected function portReservationBaseDir(): string
            {
                return $this->portRoot;
            }

            public function reservePrivatePort($type, $rangeStart, $rangeEnd): int
            {
                return $this->_configPortPrivate($type, $rangeStart, $rangeEnd);
            }
        };
    }

    private function rtorrentTransactionalFixture(string $portRoot, ?string $failType)
    {
        return new class($portRoot, $failType, [
            'ramBlock' => 250,
            'peers' => ['minimum' => 1, 'maximum' => 2],
            'uploadSlots' => 1,
        ], "mem=##memoryMax\n") extends \rtorrentConfig {
            private $portRoot;
            private $failType;

            public function __construct(string $portRoot, ?string $failType, array $resourceConfig, string $template)
            {
                $this->portRoot = $portRoot;
                $this->failType = $failType;
                parent::__construct($resourceConfig, $template);
            }

            protected function portReservationBaseDir(): string
            {
                return $this->portRoot;
            }

            protected function portReservationLockPath(): string
            {
                return $this->portRoot.'/reservation.lock';
            }

            protected function _configPortPrivate($type, $rangeStart = 2000, $rangeEnd = 65000)
            {
                if ($type === $this->failType) {
                    throw new \RuntimeException('forced '.$type.' reservation failure');
                }
                $directory = $this->portRoot.'/'.$type;
                if (!is_dir($directory)) {
                    mkdir($directory, 0755, true);
                }
                file_put_contents($directory.'/'.$rangeStart, '');
                return $rangeStart;
            }
        };
    }

    /** @return array{homeRoot:string,configRoot:string,portsBase:string,lockPath:string} */
    private function rtorrentReconcileFixture(): array
    {
        $root = $this->pmssMakeTempDir('pmss-rtorrent-reconcile-');
        $homeRoot = $root.'/home';
        $configRoot = $root.'/etc/seedbox/config';
        $portsBase = $root.'/var/lib/pmss/ports';
        $this->pmssEnsureDir($homeRoot.'/dummy');
        $this->pmssEnsureDir($configRoot.'/users');
        $this->pmssEnsureDir($portsBase);
        return array(
            'homeRoot' => $homeRoot,
            'configRoot' => $configRoot,
            'portsBase' => $portsBase,
            'lockPath' => $root.'/run/lock/rtorrent-reconcile.lock',
        );
    }
}
