<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/WelcomeViewFixture.php';
require_once __DIR__.'/../../testing/outputFixture.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/userMediaStackPanel.php';

class MediaStackPanelTest extends TestCase
{
    use WelcomeViewFixture;
    protected function setUp(): void
    {
        $this->pmssTrackEnvOverrides($this->mediaStackCgroupV2Fixture(2 * 1024 * 1024 * 1024));
    }

    private function mediaHomeCreate(string $prefix): string
    {
        return $this->pmssWriteFiles($this->pmssMakeTempDir($prefix), ['install-media-stack.sh' => "#!/bin/bash\nexit 0\n"]);
    }

    public function testFormatBytesPreservesWholeNumbersAndTrimsFractions(): void
    {
        $cases = [
            [1000 * 1024 * 1024, 0, '1000 MiB'],
            [250 * 1024 * 1024, 0, '250 MiB'],
            [100 * 1024 * 1024, 0, '100 MiB'],
            [0, 0, '0 MiB'],
            [12.5 * 1024 * 1024, 2, '12.5 MiB'],
            [12 * 1024 * 1024, 2, '12 MiB'],
        ];
        $actual = $this->pmssRunRepoInlinePhpRequireJson('etc/skel/www/scriptsIncFormat.php',
            \pmssTestingCaseRowsSource($cases, '$rows[] = pmssFormatBytes($case[0], $case[1], 2, true);'));
        $this->assertSame(array_column($cases, 2), $actual);
    }

    /** Run the media stack endpoint from a copy of the customer tree; returns its status code and body. */
    private function requestMediaStack(string $home, string $method, array $get, array $post, string $requestedWith): array
    {
        $run = $this->pmssExecInlinePhp('require_once '.var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';$_SERVER["REQUEST_METHOD"] = '.var_export($method, true).'; $_SERVER["HTTP_X_REQUESTED_WITH"] = '.var_export($requestedWith, true).';'
            .'$_GET = '.var_export($get, true).'; $_POST = '.var_export($post, true).';'
            .'\pmssTestingStdoutShutdownCapture(static function ($output) { return json_encode([http_response_code(), $output]); });'
            .'require '.var_export($home.'/www/mediaStack.php', true).';', ['HOME' => $home], '2>/dev/null');
        $lines = $run['lines'];
        return $this->pmssDecodeJsonArray((string) end($lines), $run['output']);
    }

    /** Every action of the media stack endpoint refuses a request that is not a panel POST before it touches the account. */
    public function testEndpointRequiresCustomerTreeHelper(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-endpoint-');
        foreach (glob($this->pmssRepoPath('etc/skel/www').'/*.php') as $file) {
            $this->pmssWriteFile($home.'/www/'.basename($file), (string) file_get_contents($file));
        }
        $this->pmssWriteFile($home.'/install-media-stack.sh', "#!/bin/bash\ntouch ".escapeshellarg($home.'/installer-ran')."\n");
        $routes = ['start' => [['action' => 'start'], []], 'start-stopped' => [['action' => 'start-stopped'], []],
            'app-start' => [['action' => 'app-start'], ['app' => 'sonarr']], 'secure' => [[], ['action' => 'confirm-secure-sonarr']]];
        foreach ($routes as $name => [$get, $post]) {
            foreach (['GET' => [405, ''], 'POST' => [403, ''], 'POST with another header' => [403, 'cross-site-form']] as $shape => [$status, $requestedWith]) {
                $method = strpos($shape, 'POST') === 0 ? 'POST' : 'GET';
                $answer = $this->requestMediaStack($home, $method, $get, $post, $requestedWith);
                $this->assertSame($status, $answer[0], $name.' as '.$shape.': '.$answer[1]);
                $this->assertFalse(file_exists($home.'/installer-ran'), $name.' as '.$shape.' ran the installer');
            }
        }
        // The panel's own request gets past this check (the gates behind it may still say no).
        foreach ($routes as $name => [$get, $post]) {
            $answer = $this->requestMediaStack($home, 'POST', $get, $post, 'XMLHttpRequest');
            $this->assertTrue(!in_array($answer[0], [403, 405], true), $name.': '.$answer[1]);
        }
    }
    public function testStatusIsReadyForFreshHome(): void
    {
        $home = $this->mediaHomeCreate('pmss-media-ready-');

        $status = \pmssMediaStackPanelStatusRead($home, 'fixtur01', 'seedbox.example');

        $this->pmssAssertArraySubsetSame(['state' => 'ready', 'canStart' => true], $status);
    }

    /** Freeze installed-status precedence, messages, detail order and recovery gating. */
    public function testInstalledStatusCharacterization(): void
    {
        $cases = [
            [null, 'installed', 'Media stack is installed for this account.', []],
            [['apps' => []], 'installed', 'Media stack is installed and all managed apps are running.', []],
            [['state' => 'healthy', 'apps' => ['sonarr' => ['state' => 'off']]], 'installed',
                'Media stack is installed. Apps you stopped remain off.', ['Sonarr: stopped by you.']],
            [['state' => 'degraded', 'apps' => ['sonarr' => ['state' => 'off']]], 'degraded',
                'Media stack is installed, but one or more apps are not running.', ['Sonarr: stopped by you.']],
            [['state' => 'failed', 'apps' => ['sonarr' => ['state' => 'failed', 'consecutiveFailures' => 3]]], 'failed',
                'Media stack is installed, but one or more apps failed repeatedly.', ['Sonarr: failed repeatedly (3 consecutive failed checks).']],
            [['state' => 'unexpected', 'apps' => []], 'installed', 'Media stack is installed and all managed apps are running.', []],
        ];
        foreach ([true, false] as $canRestart) {
            foreach ($cases as [$runtime, $state, $message, $details]) {
                $home = $this->mediaHomeCreate('pmss-media-installed-lock-');
                $this->pmssWriteFile($home.'/.config/jellyfin/config/network.xml', '');
                if ($canRestart) $this->pmssWriteFile($home.'/.bashrc.custom', '');
                if ($runtime !== null) $this->pmssWriteFile($home.'/.media-stack-status.json', json_encode($runtime));
                $denied = 'Media stack launch aliases are missing or unsafe.';
                if ($runtime === null) {
                    $details = [
                        'Runtime status is not available yet; the host watchdog will publish it shortly.',
                        'Use the app-level credentials in ~/.media-stack-credentials.txt; exposed apps can be secured from this panel.',
                        'If you need a rerun or cleanup, use SSH because the installer becomes interactive once files already exist.',
                        $canRestart ? 'Once the host watchdog is publishing status, a host restart starts your stopped apps once; use Start all stopped for any still down.' : $denied,
                    ];
                } else {
                    $details[] = $canRestart
                        ? 'Automatic crash-loop restart remains disabled; review the app log, then use Start all stopped for one recovery attempt.'
                        : $denied;
                }
                $status = \pmssMediaStackPanelStatusRead($home, 'fixtur01', 'seedbox.example');
                $this->assertSame(['tail', 'urls', 'security', 'canStart', 'canRestart', 'poll', 'state', 'message', 'details'], array_keys($status));
                $this->pmssAssertArraySubsetSame(['state' => $state, 'message' => $message, 'details' => $details,
                    'canRestart' => $canRestart, 'canStart' => false, 'poll' => false], $status);
            }
        }
    }

    public function testStatusBlocksWhenBinAlreadyPopulated(): void
    {
        $home = $this->mediaHomeCreate('pmss-media-blocked-bin-');
        $this->pmssWriteFile($home.'/.bin/existing', '1');

        $status = \pmssMediaStackPanelStatusRead($home, 'fixtur01', 'seedbox.example');

        $this->pmssAssertArraySubsetSame(['state' => 'blocked', 'canStart' => false], $status);
    }

    public function testStatusHandlesMemoryLimitBoundaries(): void
    {
        foreach ([
            [512 * 1024 * 1024, 'blocked', false, 'install-media-stack.sh --force'],
            [999 * 1024 * 1024, 'blocked', false, 'install-media-stack.sh --force'],
            [1000 * 1024 * 1024, 'ready', true, ''],
            [2 * 1024 * 1024 * 1024, 'ready', true, ''],
        ] as [$limitBytes, $expectedState, $expectedCanStart, $messageNeedle]) {
            $home = $this->mediaHomeCreate('pmss-media-memory-');
            $this->pmssWithEnv($this->mediaStackCgroupV2Fixture($limitBytes), function () use ($home, $expectedState, $expectedCanStart, $messageNeedle): void {
                $status = \pmssMediaStackPanelStatusRead($home, 'fixtur01', 'seedbox.example');

                $this->pmssAssertArraySubsetSame(['state' => $expectedState, 'canStart' => $expectedCanStart], $status);
                if ($messageNeedle !== '') {
                    $this->assertStringContainsString($messageNeedle, $status['message']);
                }
            });
        }
    }

    public function testMemoryLimitReaderUsesParentV1CgroupLimit(): void
    {
        $root = $this->pmssMakeTempDir('pmss-media-cgroup-v1-');
        $cgroupFile = $this->pmssWriteFile($root.'/proc-self-cgroup', "8:memory:/user.slice/user-1000.slice/session.scope\n");
        $this->pmssWriteFile($root.'/memory/user.slice/user-1000.slice/memory.limit_in_bytes', (string) (768 * 1024 * 1024)."\n");

        $this->pmssWithEnv(array(
            'PMSS_MEDIA_STACK_CGROUP_FILE' => $cgroupFile,
            'PMSS_MEDIA_STACK_CGROUP_ROOT' => $root,
        ), function (): void {
            $this->assertSame(768 * 1024 * 1024, \pmssMediaStackPanelMemoryLimitBytesRead());
        });
    }

    public function testStartGateReportsMissingInstallerBeforePopulatedBin(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-gate-priority-');
        $this->pmssWriteFile($home.'/.bin/existing', '1');

        $gate = \pmssMediaStackPanelStartGateRead($home);

        $this->pmssAssertArraySubsetSame(['ok' => false, 'message' => 'Media stack installer is missing from this account.'], $gate);
    }

    public function testStatusOnlyShowsInstalledUrlsWhenJellyfinConfigExists(): void
    {
        $home = $this->mediaHomeCreate('pmss-media-installed-');
        $this->pmssWriteRelativeFile($home, '.config/jellyfin/config/network.xml', '<NetworkConfiguration />');
        $status = \pmssMediaStackPanelStatusRead($home, 'fixtur01', 'seedbox.example');

        $this->assertSame('installed', $status['state']);
        $this->assertStringContainsString('/public-fixtur01/jellyfin/web/', $status['urls']['Jellyfin']);
        $this->assertSame(array('Jellyfin'), array_keys($status['urls']));
    }

    public function testStatusShowsUrlsForEachAppMarkerShape(): void
    {
        $cases = array(
            array('Radarr', '.config/radarr', 'dir'),
            array('Sonarr', '.bin/Sonarr/Sonarr.dll', 'file'),
            array('Prowlarr', '.config/prowlarr', 'dir'),
            array('SABnzbd', '.bin/sabnzbd/sabnzbd/SABnzbd.py', 'file'),
        );
        foreach ($cases as $index => $case) {
            [$label, $marker, $type] = $case;
            $home = $this->mediaHomeCreate('pmss-media-app-marker-'.$index.'-');
            $this->pmssWriteRelativeFile($home, '.config/jellyfin/config/network.xml', '<NetworkConfiguration />');
            if ($type === 'dir') {
                $this->pmssEnsureDir($home.'/'.$marker);
            } else {
                $this->pmssWriteRelativeFile($home, $marker, 'marker');
            }

            $status = \pmssMediaStackPanelStatusRead($home, 'fixtur01', 'seedbox.example');

            $this->assertTrue(isset($status['urls'][$label]), $label.' marker should expose its URL.');
        }
    }

    public function testStatusSkipsAutobrrMarkerWithoutProxyFragment(): void
    {
        $home = $this->mediaHomeCreate('pmss-media-autobrr-marker-');
        $this->pmssWriteRelativeFile($home, '.config/jellyfin/config/network.xml', '<NetworkConfiguration />');
        $this->pmssWriteRelativeFile($home, '.bin/autobrr/autobrr', 'marker');

        $status = \pmssMediaStackPanelStatusRead($home, 'fixtur01', 'seedbox.example');

        $this->assertFalse(isset($status['urls']['Autobrr']));
    }

    public function testStatusShowsAutobrrUrlFromProxyFragmentWithoutInstallMarkers(): void
    {
        $home = $this->mediaHomeCreate('pmss-media-autobrr-proxy-');
        $this->pmssWriteRelativeFile($home, '.config/jellyfin/config/network.xml', '<NetworkConfiguration />');
        $this->pmssWriteRelativeFile(
            $home,
            '.lighttpd/custom.d/autobrr-custom.conf',
            '$HTTP["url"] =~ "^/autobrr(?:/|$)" { "map-urlpath" => ( "/autobrr" => "" ) }'
        );

        $status = \pmssMediaStackPanelStatusRead($home, 'fixtur01', 'seedbox.example');

        $this->assertSame('https://seedbox.example/public-fixtur01/autobrr/', $status['urls']['Autobrr']);
    }

    /** Read and render real panel state with process observations isolated from the host. */
    private function customerAppsRead(string $home, string $panes = ''): array
    {
        return $this->pmssRunRepoInlinePhpRequireJson('etc/skel/www/userMediaStackPanel.php',
            'function pmssFrontendShellExec($command) { return '.var_export($panes, true).'; }'
            .'function pmssCustomerNativePidsRead(array $binaries): array { return []; }'
            .'function pmssCustomerManagedAppDefinitions() { return []; }'
            .'$status = pmssCustomerAppsStatusRead('.var_export($home, true).', "fixtur01", "seedbox.example");'
            .'foreach ($status["apps"] as $id => $app) $status["rows"][$id] = pmssCustomerAppRowHtmlBuild($id, $app);'
            .'echo json_encode($status);');
    }

    public function testAutobrrRouteOnlyStateKeepsOpenWithoutProcessControls(): void
    {
        $pane = 'autobrr|cd "$HOME/.bin/autobrr" && ./autobrr';
        // Owner-managed state precedes stop markers and even a matching tmux pane without its binary.
        $cases = [[true, false, false, '', 'self-run'], [true, false, true, '', 'self-run'],
            [true, false, false, 'autobrr|/other/autobrr', 'self-run'], [true, false, true, $pane, 'self-run'],
            [true, true, false, '', 'not-running'], [true, true, true, $pane, 'off'],
            [true, true, false, $pane, 'running'], [false, true, false, '', null]];
        foreach ($cases as [$route, $binary, $disabled, $panes, $expected]) {
            $home = $this->mediaHomeCreate('pmss-media-owner-');
            if ($route) $this->pmssWriteRelativeFile($home, '.lighttpd/custom.d/custom.conf', '$HTTP["url"] =~ "^/autobrr(?:/|$)" {}');
            if ($binary) $this->pmssWriteRelativeFile($home, '.bin/autobrr/autobrr', 'marker');
            if ($disabled) $this->pmssWriteRelativeFile($home, '.autobrrDisable', '');
            $status = $this->customerAppsRead($home, $panes);
            $this->assertSame($route, $status['installed']);
            if ($expected === null) {
                // A binary alone still cannot admit Autobrr without a proxy route (#778).
                $this->assertFalse(isset($status['apps']['autobrr']));
                continue;
            }
            $app = $status['apps']['autobrr'];
            $this->assertSame($expected, $app['state']);
            $this->assertSame('https://seedbox.example/public-fixtur01/autobrr/', $app['url']);
            $html = $status['rows']['autobrr'];
            $this->assertStringContainsString('>Open</a>', $html);
            if ($expected === 'self-run') {
                $this->assertStringContainsAndOmitsStrings(['pill p-off">Managed by you', 'No login set'],
                    ['data-action=', 'Not running', '>Running<', 'Stopped by you'], $html);
                // Security observations remain the same; the row does not offer installer actions.
                $security = \pmssMediaStackPanelSecurityStatusesRead($home, 'fixtur01', 'seedbox.example')['autobrr'];
                $this->pmssAssertArraySubsetSame(['security' => $security['status'], 'protected' => $security['protected'],
                    'exposed' => !$security['protected'], 'canSecure' => $security['canSecure']], $app);
                $app['canSecure'] = true;
                $this->assertStringNotContainsString('data-action=', \pmssCustomerAppRowHtmlBuild('autobrr', $app));
            } elseif ($expected === 'not-running') {
                $this->assertStringContainsAllStrings(['Not running', 'data-action="start"', 'data-action="log"'], $html);
            } elseif ($expected === 'running') {
                $this->assertStringContainsAllStrings(['data-action="restart"', 'data-action="stop"'], $html);
            } else {
                $this->assertStringContainsAllStrings(['Stopped by you', 'data-action="start"'], $html);
            }
        }
    }

    public function testRadarrBinaryWithoutConfigKeepsInstallerControls(): void
    {
        // Config-first secure markers must not misclassify another app's installer binary.
        $home = $this->mediaHomeCreate('pmss-media-radarr-binary-');
        $this->pmssWriteRelativeFile($home, '.bin/Radarr/Radarr.dll', 'marker');
        $status = $this->customerAppsRead($home);
        $this->assertTrue($status['installed']);
        $this->assertSame('not-running', $status['apps']['radarr']['state']);
        $this->assertStringContainsAllStrings(['Not running', 'data-action="start"'], $status['rows']['radarr']);
    }

    public function testSelfRunAutobrrWithoutUsersKeepsLoginWarning(): void
    {
        if (!class_exists('SQLite3')) throw new SkipTest('SQLite3 helper not present in this PHP runtime');
        $home = $this->mediaHomeCreate('pmss-media-owner-login-');
        $this->pmssWriteRelativeFile($home, '.lighttpd/custom.d/custom.conf', '$HTTP["url"] =~ "^/autobrr(?:/|$)" {}');
        $this->pmssEnsureDir($home.'/.config/autobrr');
        $db = new \SQLite3($home.'/.config/autobrr/autobrr.db');
        // A readable, empty user table still represents an exposed app.
        $db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT)');
        $db->close();
        $status = $this->customerAppsRead($home);
        $this->assertSame('self-run', $status['apps']['autobrr']['state']);
        $this->assertTrue($status['apps']['autobrr']['exposed']);
        $this->assertStringContainsAndOmitsStrings(['Managed by you', 'No login set', '>Open</a>'],
            ['data-action='], $status['rows']['autobrr']);
    }

    public function testSelfRunAutobrrTileOpensWithoutStartOrRestart(): void
    {
        $result = $this->runWelcomeHome('$tiles = pmssWelcomeHomeAppsBuild(["apps" => ["autobrr" => '
            .'["state" => "self-run", "url" => "/autobrr/"]]], false);'
            .'$tile = array_column($tiles, null, "id")["autobrr"];'
            .'echo json_encode([$tile, pmssWelcomeHomeAppTileHtml($tile), pmssWelcomeHomeStateWord("self-run")]);');
        $this->pmssAssertArraySubsetSame(['action' => 'open', 'open' => true, 'start' => false, 'restart' => false], $result[0]);
        $this->assertStringContainsAndOmitsStrings(['Managed by you', 'href="/autobrr/"', '>Open'],
            ['data-tile-action=', 'h-state-warn', 'h-state-bad'], $result[1]);
        $this->assertSame(['Managed by you', ''], $result[2]);
    }

    public function testSecurityStatusDetectsConfiguredAuthPerApp(): void
    {
        $home = $this->mediaHomeCreate('pmss-media-auth-protected-');
        $this->pmssWriteRelativeFile($home, '.config/radarr/config.xml', "<Config>\n<AuthenticationMethod>Forms</AuthenticationMethod>\n<AuthenticationRequired>Enabled</AuthenticationRequired>\n</Config>\n");
        $this->pmssWriteRelativeFile($home, '.bin/Radarr/Radarr.dll', 'marker');
        $this->pmssWriteRelativeFile($home, '.config/sabnzbd/sabnzbd.ini', "[misc]\nusername = fixtur01\npassword = secret\n");
        $this->pmssWriteRelativeFile($home, '.bin/sabnzbd/sabnzbd/SABnzbd.py', 'marker');
        $this->pmssWriteRelativeFile($home, '.config/jellyfin/config/network.xml', '<NetworkConfiguration />');
        $this->pmssWriteRelativeFile($home, '.config/jellyfin/config/system.xml', '<IsStartupWizardCompleted>true</IsStartupWizardCompleted>');
        $this->pmssWriteRelativeFile($home, '.bin/jellyfin/jellyfin.dll', 'marker');

        $status = \pmssMediaStackPanelStatusRead($home, 'fixtur01', 'seedbox.example');

        $this->assertTrue($status['security']['radarr']['protected']);
        $this->assertTrue($status['security']['sabnzbd']['protected']);
        $this->assertTrue($status['security']['jellyfin']['protected']);
        $this->assertSame('Protected', $status['security']['radarr']['status']);
    }

    public function testSecurityStatusShowsExposedActionForUnprotectedApp(): void
    {
        $home = $this->mediaHomeCreate('pmss-media-auth-exposed-');
        $this->pmssWriteRelativeFile($home, '.config/sonarr/config.xml', "<Config>\n<AuthenticationMethod>None</AuthenticationMethod>\n<AuthenticationRequired>Disabled</AuthenticationRequired>\n</Config>\n");
        $this->pmssWriteRelativeFile($home, '.bin/Sonarr/Sonarr.dll', 'marker');

        $status = \pmssMediaStackPanelStatusRead($home, 'fixtur01', 'seedbox.example');
        $html = \pmssMediaStackPanelHtmlBuild($status);

        $this->assertFalse($status['security']['sonarr']['protected']);
        $this->assertSame('confirm-secure-sonarr', $status['security']['sonarr']['action']);
        $this->assertStringContainsString('Exposed', $html);
        $this->assertStringNotContainsString('Secure this app', $html);
    }

    public function testSecurityStatusDetectsAutobrrSqliteUser(): void
    {
        if (!class_exists('SQLite3')) {
            throw new SkipTest('SQLite3 helper not present in this PHP runtime');
        }

        $home = $this->mediaHomeCreate('pmss-media-auth-autobrr-');
        $this->pmssWriteRelativeFile(
            $home,
            '.lighttpd/custom.d/autobrr-custom.conf',
            '$HTTP["url"] =~ "^/autobrr(?:/|$)" { "map-urlpath" => ( "/autobrr" => "" ) }'
        );
        $this->pmssWriteRelativeFile($home, '.bin/autobrr/autobrr', 'marker');
        $this->pmssWriteRelativeFile($home, '.bin/autobrr/autobrrctl', 'marker');
        $this->pmssEnsureDir($home.'/.config/autobrr');
        $db = new \SQLite3($home.'/.config/autobrr/autobrr.db');
        $db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT)');
        $db->exec("INSERT INTO users (username) VALUES ('fixtur01')");
        $db->close();

        $status = \pmssMediaStackPanelStatusRead($home, 'fixtur01', 'seedbox.example');

        $this->assertTrue($status['security']['autobrr']['protected']);
    }

    public function testAppPolicyBehaviorSnapshot(): void
    {
        $home = $this->mediaHomeCreate('pmss-media-app-policy-');
        // Autobrr's config directory is deliberately empty; the writer creates other parents.
        $this->pmssEnsureDir($home.'/.config/autobrr');
        $this->pmssWriteFiles($home, array_fill_keys([
            '.bin/jellyfin/jellyfin.dll', '.config/jellyfin/config/network.xml',
            '.bin/Radarr/Radarr.dll', '.config/radarr/config.xml',
            '.bin/Sonarr/Sonarr.dll', '.config/sonarr/config.xml',
            '.bin/Prowlarr/Prowlarr.dll', '.config/prowlarr/config.xml',
            '.bin/sabnzbd/sabnzbd/SABnzbd.py', '.config/sabnzbd/sabnzbd.ini',
            '.bin/autobrr/autobrr', '.bin/autobrr/autobrrctl',
        ], 'fixture'));
        $this->pmssWriteRelativeFile(
            $home,
            '.lighttpd/custom.d/autobrr-custom.conf',
            '$HTTP["url"] =~ "^/autobrr(?:/|$)" { "map-urlpath" => ( "/autobrr" => "" ) }'
        );

        $apps = array('jellyfin', 'radarr', 'sonarr', 'prowlarr', 'sabnzbd', 'autobrr');
        $labels = array();
        $prerequisites = array();
        $actions = array();
        foreach ($apps as $app) {
            $labels[$app] = \pmssMediaStackPanelAppLabelRead($app);
            $prerequisites[$app] = \pmssMediaStackPanelAppSecurePrerequisitesRead($home, $app);
            $actions[] = \pmssMediaStackPanelSecureActionAppIdRead('confirm-secure-'.$app);
        }

        $this->assertSame(array_fill_keys($apps, true), \pmssMediaStackPanelExpectedAppIdsRead($home));
        $this->assertSame(array(
            'jellyfin' => 'Jellyfin',
            'radarr' => 'Radarr',
            'sonarr' => 'Sonarr',
            'prowlarr' => 'Prowlarr',
            'sabnzbd' => 'SABnzbd',
            'autobrr' => 'Autobrr',
        ), $labels);
        $this->assertSame(array_fill_keys($apps, true), $prerequisites);
        $this->assertSame($apps, $actions);
        $this->assertSame(array(
            'Jellyfin' => 'https://seedbox.example/public-fixtur01/jellyfin/web/',
            'Radarr' => 'https://seedbox.example/public-fixtur01/radarr/',
            'Sonarr' => 'https://seedbox.example/public-fixtur01/sonarr/',
            'Prowlarr' => 'https://seedbox.example/public-fixtur01/prowlarr/',
            'SABnzbd' => 'https://seedbox.example/public-fixtur01/sabnzbd/',
            'Autobrr' => 'https://seedbox.example/public-fixtur01/autobrr/',
        ), \pmssMediaStackPanelUrlsRead($home, 'fixtur01', 'seedbox.example'));
        $this->assertSame(array(
            'Sonarr: running.',
            'Radarr: failed repeatedly (3 consecutive failed checks).',
            'Autobrr: not running.',
        ), \pmssMediaStackPanelRuntimeDetailsRead(array('apps' => array(
            'sonarr' => array('state' => 'running'),
            'radarr' => array('state' => 'failed', 'consecutiveFailures' => 3),
            'autobrr' => array('state' => 'pending'),
        ))));
    }

    public function testStatusShowsRuntimeAppsWhenWatchdogSnapshotExists(): void
    {
        $home = $this->mediaHomeCreate('pmss-media-runtime-status-');
        $this->pmssWriteRelativeFile($home, '.config/jellyfin/config/network.xml', '<NetworkConfiguration />');
        $this->pmssWriteRelativeFile($home, '.bashrc.custom', "alias sonarr='true'\n");
        $this->pmssWriteRelativeFile($home, '.media-stack-status.json', json_encode(array(
            'state' => 'degraded',
            'apps' => array(
                'sonarr' => array('state' => 'running', 'consecutiveFailures' => 0),
                'radarr' => array('state' => 'failed', 'consecutiveFailures' => 3),
            ),
        )));

        $status = \pmssMediaStackPanelStatusRead($home, 'fixtur01', 'seedbox.example');

        $this->pmssAssertArraySubsetSame(['state' => 'degraded', 'canRestart' => true], $status);
        $this->assertStringContainsString('Radarr: failed repeatedly (3 consecutive failed checks).', implode(' ', $status['details']));
    }

    public function testStatusIgnoresUnrelatedLivePid(): void
    {
        $home = $this->mediaHomeCreate('pmss-media-running-');
        $this->pmssWriteRelativeFile($home, '.install-media-stack-web.pid', (string) getmypid());
        $status = \pmssMediaStackPanelStatusRead($home, 'fixtur01', 'seedbox.example');

        $this->pmssAssertArraySubsetSame(['state' => 'ready', 'poll' => false], $status);
    }

    public function testPidRequiresExactInstallerIdentity(): void
    {
        $home = $this->mediaHomeCreate('pmss-media-pid-');
        $this->assertFalse(\pmssMediaStackPanelPidRunning($home, 0));
        $this->assertFalse(\pmssMediaStackPanelPidRunning($home, 1));
        $this->assertFalse(\pmssMediaStackPanelPidRunning($home, getmypid()));

        $this->pmssWriteFile($home.'/install-media-stack.sh', "#!/bin/bash\nsleep 5\n:\n");
        $command = 'nohup /bin/bash '.escapeshellarg($home.'/install-media-stack.sh').' --extra >/dev/null 2>&1 </dev/null & echo $!';
        $pid = (int) shell_exec($command);
        try {
            $this->assertTrue($pid > 1);
            $this->assertFalse(\pmssMediaStackPanelPidRunning($home, $pid));
        } finally {
            if ($pid > 1 && function_exists('posix_kill')) {
                @posix_kill($pid, SIGTERM);
            }
        }
    }

    public function testStatusShowsFailedLogWhenPreviousRunStopped(): void
    {
        $home = $this->mediaHomeCreate('pmss-media-failed-');
        $this->pmssWriteRelativeFile($home, '.install-media-stack.log', "[ERR ] Download failed\nPartial output\n");
        $status = \pmssMediaStackPanelStatusRead($home, 'fixtur01', 'seedbox.example');

        $this->assertSame('failed', $status['state']);
        $this->assertStringContainsString('Download failed', $status['tail']);
    }

    public function testStatusShowsFileQuotaFailure(): void
    {
        foreach (array(
            array('[ERR ] File-count quota is too small: media stack needs about 20000 free files;', 'insufficient file quota'),
            array('[ERR ] File quota reached during media stack install; free account files and retry.', 'File quota reached'),
        ) as $case) {
            list($line, $message) = $case;
            $home = $this->mediaHomeCreate('pmss-media-quota-');
            $this->pmssWriteRelativeFile($home, '.install-media-stack.log', $line."\n");
            $status = \pmssMediaStackPanelStatusRead($home, 'fixtur01', 'seedbox.example');
            $this->assertSame('failed', $status['state']);
            $this->assertStringContainsString($message, $status['message']);
        }
    }

    public function testStatusShowsFileQuotaFailureAfterPartialInstall(): void
    {
        $home = $this->mediaHomeCreate('pmss-media-quota-partial-');
        $this->pmssWriteFiles($home, [
            '.bin/Sonarr/Sonarr.dll' => 'partial',
            '.install-media-stack.log' => "[ERR ] File quota reached during media stack install; free account files and retry.\n",
        ]);

        $status = \pmssMediaStackPanelStatusRead($home, 'fixtur01', 'seedbox.example');
        $this->pmssAssertArraySubsetSame(['state' => 'failed', 'canStart' => false], $status);
    }

    public function testHtmlIncludesMediaStackCredentialsNotice(): void
    {
        $html = \pmssMediaStackPanelHtmlBuild(array(
            'state' => 'installed',
            'message' => 'Media stack is installed for this account.',
            'details' => array('Use the app-level credentials in ~/.media-stack-credentials.txt; exposed apps can be secured from this panel.'),
            'tail' => '',
            'urls' => array('Jellyfin' => 'https://seedbox.example/public-fixtur01/jellyfin/web/'),
        ));

        $this->assertStringContainsAllStrings(['.media-stack-credentials.txt', 'public-fixtur01/jellyfin'], $html);
    }

    public function testStartCommandIncludesPidFileAndScriptPath(): void
    {
        $home = '/home/fixtur01';
        $command = \pmssMediaStackPanelStartCommandBuild($home, 'fixtur01');

        $this->assertStringContainsAllStrings(['.install-media-stack-web.pid', 'install-media-stack.sh', "USER='fixtur01'"], $command);
    }

    public function testStartCommandDetachesInstallerFromFrontendPipe(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-detach-');
        $this->pmssWriteFile($home.'/install-media-stack.sh', "#!/bin/bash\nsleep 20\n:\n");

        \pmssFrontendShellExec(\pmssMediaStackPanelStartCommandBuild($home, 'fixtur01'));

        // The installer is still running when the frontend command has returned: it did not hold the command's output open.
        $pid = \pmssMediaStackPanelPidRead($home);
        try {
            $this->assertTrue(\pmssMediaStackPanelPidRunning($home, $pid), 'PID file must identify a live installer process that outlived the frontend command.');
            $this->assertFalse(\pmssMediaStackPanelPidRunning($home.'/other', $pid), 'Another installer path must not match.');
        } finally {
            // Nothing is left sleeping: its child first, then the installer.
            if ($pid > 1 && \pmssMediaStackPanelPidRunning($home, $pid)) $this->pmssExecShellCommand('pkill -TERM -P '.$pid.'; kill '.$pid);
        }
    }

    public function testRecoveryCommandUsesFixedInstallerMode(): void
    {
        $command = \pmssMediaStackPanelRecoveryCommandBuild('/home/fixtur01', 'fixtur01');

        $this->assertStringContainsAllStrings([
            "HOME='/home/fixtur01'",
            "USER='fixtur01'",
            "'/home/fixtur01/install-media-stack.sh' --start-stopped",
            'pmss-media-stack-started',
        ], $command);
    }

    public function testSecureActionAndCommandUseHardcodedAppAllowlist(): void
    {
        $this->assertSame('radarr', \pmssMediaStackPanelSecureActionAppIdRead('confirm-secure-radarr'));
        $this->assertSame(null, \pmssMediaStackPanelSecureActionAppIdRead('confirm-secure-../../evil'));

        $command = \pmssMediaStackPanelSecureCommandBuild('/home/fixtur01', 'fixtur01', 'radarr');
        $this->assertStringContainsAllStrings([
            "HOME='/home/fixtur01'",
            "USER='fixtur01'",
            "'/home/fixtur01/install-media-stack.sh'",
            "'--secure-app=radarr'",
        ], $command);
        $this->assertStringContainsAndOmitsStrings([], array('&&' => $command, ';' => $command, '||' => $command), $command);
        $this->assertSame('', \pmssMediaStackPanelSecureCommandBuild('/home/fixtur01', 'fixtur01', '../../evil'));
    }

    public function testRecoveryRequestRequiresAjaxPost(): void
    {
        $this->assertTrue(\pmssMediaStackPanelRecoveryRequestAllowed(array(
            'REQUEST_METHOD' => 'POST',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        )));
        foreach (array(
            array(),
            array('REQUEST_METHOD' => 'GET', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'),
            array('REQUEST_METHOD' => 'POST'),
            array('REQUEST_METHOD' => 'POST', 'HTTP_X_REQUESTED_WITH' => 'cross-site-form'),
        ) as $server) {
            $this->assertFalse(\pmssMediaStackPanelRecoveryRequestAllowed($server));
        }
    }

    public function testRecoveryGateRejectsMissingAndSymlinkedAliases(): void
    {
        $home = $this->mediaHomeCreate('pmss-media-recovery-gate-');
        $this->assertFalse(\pmssMediaStackPanelRecoveryGateRead($home)['ok']);

        $target = $this->pmssWriteRelativeFile($home, '.bashrc.custom-target', "alias sonarr='true'\n");
        @symlink($target, $home.'/.bashrc.custom');
        $this->assertFalse(\pmssMediaStackPanelRecoveryGateRead($home)['ok']);

        @unlink($home.'/.bashrc.custom');
        $this->pmssWriteRelativeFile($home, '.bashrc.custom', "alias sonarr='true'\n");
        $this->assertTrue(\pmssMediaStackPanelRecoveryGateRead($home)['ok']);
    }

    public function testCustomerHomePathBuildsStableInstallerPaths(): void
    {
        $home = '/home/fixtur01/';

        $this->assertSame('/home/fixtur01/install-media-stack.sh', \pmssCustomerHomePath($home, 'install-media-stack.sh'));
        $this->assertSame('/home/fixtur01/.install-media-stack.log', \pmssCustomerHomePath($home, '.install-media-stack.log'));
        $this->assertSame('/home/fixtur01/.install-media-stack-web.pid', \pmssCustomerHomePath($home, '.install-media-stack-web.pid'));
    }

    public function testBrowserUrlsFollowAccountPathRoutesAndOldRoutesGetANotice(): void
    {
        // Routes written by the current installer serve each app under /user-fixtur01/apps/.
        $home = $this->mediaHomeCreate('pmss-media-account-path-');
        $this->pmssWriteRelativeFile($home, '.config/jellyfin/config/network.xml', '<NetworkConfiguration />');
        $this->pmssEnsureDir($home.'/.config/sonarr');
        $this->pmssWriteRelativeFile($home, '.lighttpd/custom.d/media-stack.conf', implode("\n", array(
            '$HTTP["url"] =~ "^/sonarr($|/)" {', '}',
            '$HTTP["url"] =~ "^/user-fixtur01/apps/sonarr($|/)" {', '}',
            '$HTTP["url"] =~ "^/user-fixtur01/apps/jellyfin($|/)" {', '}',
        ))."\n");
        $status = \pmssMediaStackPanelStatusRead($home, 'fixtur01', 'seedbox.example');
        $this->assertSame('https://seedbox.example/user-fixtur01/apps/sonarr/', $status['urls']['Sonarr']);
        $this->assertSame('https://seedbox.example/user-fixtur01/apps/jellyfin/web/', $status['urls']['Jellyfin']);
        $this->assertStringNotContainsString('--move-app-paths', implode("\n", $status['details']));
        $this->assertFalse(\pmssMediaStackPanelAppPathsMoveNeeded($home, 'fixtur01'));

        // Routes from an earlier install keep the public path and show how to move.
        $legacy = $this->mediaHomeCreate('pmss-media-public-path-');
        $this->pmssWriteRelativeFile($legacy, '.config/jellyfin/config/network.xml', '<NetworkConfiguration />');
        $this->pmssWriteRelativeFile($legacy, '.lighttpd/custom.d/media-stack.conf', '$HTTP["url"] =~ "^/jellyfin($|/)" {'."\n}\n");
        $status = \pmssMediaStackPanelStatusRead($legacy, 'fixtur01', 'seedbox.example');
        $this->assertSame('https://seedbox.example/public-fixtur01/jellyfin/web/', $status['urls']['Jellyfin']);
        $this->assertTrue(\pmssMediaStackPanelAppPathsMoveNeeded($legacy, 'fixtur01'));
        $this->assertStringContainsString('bash ~/install-media-stack.sh --move-app-paths', implode("\n", $status['details']));
    }

    private function mediaStackCgroupV2Fixture(int $limitBytes): array
    {
        $root = $this->pmssMakeTempDir('pmss-media-cgroup-v2-');
        $cgroupFile = $this->pmssWriteFile($root.'/proc-self-cgroup', "0::/user.slice/user-1000.slice/session.scope\n");
        $this->pmssWriteFile($root.'/user.slice/user-1000.slice/session.scope/memory.high', "max\n");
        $this->pmssWriteFile($root.'/user.slice/user-1000.slice/memory.high', (string) $limitBytes."\n");

        return array(
            'PMSS_MEDIA_STACK_CGROUP_FILE' => $cgroupFile,
            'PMSS_MEDIA_STACK_CGROUP_ROOT' => $root,
        );
    }

}
