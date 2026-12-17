<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/users/panelFiles.php';
require_once dirname(__DIR__, 4).'/scripts/dev/appsLsioCatalogBuild.php';
ob_start();
require_once dirname(__DIR__, 4).'/etc/skel/www/apps.php';
ob_end_clean();

/** Customer Apps tab contract: live controls and a closed wiki catalog. */
class AppsCatalogTest extends TestCase
{
    public function testRunningToggleAppCannotOpenBeforeItsRouteAnswers(): void
    {
        $catalog = require $this->pmssRepoPath('etc/skel/www/toggleAppCatalog.php');
        foreach ($catalog as $id => $definition) {
            $app = array('state' => 'running', 'kind' => 'managed', 'url' => $id.'/');
            $html = \pmssCustomerAppRowHtmlBuild($id, $app);
            $this->assertStringContainsAndOmitsStrings(array('disabled data-app-route="'.$id.'/"', 'data-app-href="'.$id.'/"',
                'Waiting for the app route', '>Open</button>', '>Restart</button>', '>Turn off</button>'), array(' href='), $html);
            foreach (array('off', 'stopped', 'not secured', 'gave up') as $state) {
                $app['state'] = $state;
                $this->assertStringNotContainsString('data-app-route=', \pmssCustomerAppRowHtmlBuild($id, $app));
            }
        }
        // Other apps keep their existing link contract.
        $html = \pmssCustomerAppRowHtmlBuild('rclone', array('state' => 'running', 'kind' => 'managed', 'url' => 'rclone/'));
        $this->assertStringContainsAndOmitsStrings(array('href="rclone/"'), array('data-app-route='), $html);
        // OpenClaw opens through apps.php, which redirects to its gateway: Open waits for the gateway's path (Refs #1247).
        $html = \pmssCustomerAppRowHtmlBuild('openclaw', array('state' => 'running', 'kind' => 'managed', 'url' => 'apps.php?managed=openclaw&action=open'));
        $this->assertStringContainsAndOmitsStrings(array('disabled data-app-route="openclaw/"', 'data-app-href="apps.php?managed=openclaw&amp;action=open"'), array(' href="apps.php'), $html);
        $this->assertSame(null, \pmssCustomerAppOpenRoute('rclone', 'rclone/'));
    }

    public function testToggleRouteProbeEnablesOpenOnlyOnSuccessAndRetriesFailures(): void
    {
        $js = \pmssActionScriptJs();
        $start = strpos($js, 'function pmssAppsRoutesCheck()');
        $end = strpos($js, 'function pmssAppsUpdatingResponse(', $start);
        $probe = substr($js, $start, $end - $start);
        $failure = substr($probe, strpos($probe, '.fail(function(xhr)'));
        // The probe is page JavaScript and this suite has no JavaScript runner: only its contract is checked, a GET to the route
        // that enables Open on success and keeps retrying a failure.
        $this->assertStringContainsAllStrings(array("type: 'GET'", "dataType: 'text'", 'cache: false',
            ").done(enable).fail(function(xhr)", "$('button[data-app-route]')",
            'xhr.status >= 400 && xhr.status < 500 && xhr.status !== 404) { enable(); return; }'), $probe);
        $this->assertStringContainsAndOmitsStrings(array("button.data('checking', false)",
            '$.contains(document, button[0])', 'pmssAppsRoutesCheck(); }, 2000)'), array(".attr('href'"), $failure);
    }

    public function testOpenClawManagedDefinitionPreservesExistingRowsAndBuildsJavascriptMap(): void
    {
        $definitions = \pmssCustomerManagedAppDefinitions();
        $this->assertSame(array('enable' => '../.qbittorrentEnable', 'endpoint' => 'qbittorrent.php',
            'binaries' => array('/usr/bin/qbittorrent-nox', '/usr/local/bin/qbittorrent-nox')), $definitions['qBittorrent']);
        $this->assertSame(array('enable' => '../.rcloneEnable', 'endpoint' => 'rclone.php',
            'binaries' => array('/usr/bin/rclone')), $definitions['rclone']);
        $this->assertSame(array('enable' => '../.delugeEnable', 'endpoint' => 'deluge.php',
            'binaries' => array('/usr/bin/deluged', '/usr/local/bin/deluged', '/usr/bin/deluge-web', '/usr/local/bin/deluge-web')), $definitions['Deluge']);
        $row = $definitions['openclaw'];
        $this->assertTrue($row['installable']);
        $this->pmssAssertArraySubsetSame(['waitSeconds' => 180, 'stateFile' => '.openclaw/check.state'], $row);
        $js = \pmssActionScriptJs();
        $this->assertStringContainsAllStrings(array('var pmssManagedAppEndpoints = ', '"openclaw":"apps.php?managed=openclaw"',
            '"openclaw":180', 'pmssManagedAppEndpoints[id]'), $js);
        // One click starts an app in our own service: no accept or confirm step before Turn on (operator 2026-10-24).
        $this->assertFalse(isset($row['consent']));
    }

    public function testOpenClawInstallableRowNeedsReservedPortAndOffersSharedControls(): void
    {
        $home = $this->pmssMakeTempDir('pmss-oc-row-');
        $read = static function () use ($home): array { return \pmssCustomerAppsStatusRead($home, 'fixtur01', 'server.example'); };
        $this->assertFalse(isset($read()['apps']['openclaw']));
        $this->pmssWriteFile($home.'/.media-stack-port-openclaw', "23000\n");
        $app = $read()['apps']['openclaw'];
        $this->assertSame('off', $app['state']);
        $html = \pmssCustomerAppRowHtmlBuild('openclaw', $app);
        $this->assertStringContainsAllStrings(array('Turn on', 'Show log', 'OpenClaw'), $html);
        mkdir($home.'/.openclaw');
        touch($home.'/.openclaw/gateway.env');
        foreach (array('healthy 0 1' => 'not-running', 'failed 1 1' => 'failed', 'gave_up 1' => 'gave up') as $state => $expected) {
            $this->pmssWriteFile($home.'/.openclaw/check.state', $state);
            $this->assertSame($expected, $read()['apps']['openclaw']['state']);
        }
        touch($home.'/.openclaw/pmss-stopped');
        $this->assertSame('off', $read()['apps']['openclaw']['state']);
        $app['state'] = 'running';
        $html = \pmssCustomerAppRowHtmlBuild('openclaw', $app);
        $this->assertStringContainsAllStrings(array('Restart', 'Turn off', 'Show log', 'data-app-href="apps.php?managed=openclaw&amp;action=open"', 'disabled data-app-route="openclaw/"'), $html);
    }

    public function testOpenClawRefusesOlderSharedLauncherHelpers(): void
    {
        // A healed older userMediaStackPanel.php ignores the launcher argument and would start the Media Stack installer.
        require_once dirname(__DIR__, 4).'/etc/skel/www/userOpenClaw.php';
        $this->assertTrue(\pmssOpenClawPanelHelpersCurrent());
        $this->assertFalse(\pmssOpenClawPanelHelpersCurrent(array('strlen' => 2)));
        $this->assertFalse(\pmssOpenClawPanelHelpersCurrent(array('pmssOpenClawNoSuchHelper' => 1)));
        $this->assertTrue(\pmssOpenClawPanelHelpersCurrent(array('str_replace' => 3)));
        // The callers refuse too: next to an older userMediaStackPanel.php neither the runtime check nor the status read goes on.
        $dir = $this->pmssMakeTempDir('pmss-oc-old-helpers-');
        $this->pmssWriteFiles($dir, ['www/scriptsInc.php' => "<?php\n", 'www/userMediaStackPanel.php' => "<?php function pmssMediaStackPanelStartCommandBuild(\$a, \$b) { return ''; }\n",
            'bin/install-openclaw' => "<?php function ocPaths(\$home) { return array(); }\n"]);
        copy(dirname(__DIR__, 4).'/etc/skel/www/userOpenClaw.php', $dir.'/www/userOpenClaw.php');
        $run = $this->pmssExecInlinePhp('require '.var_export($dir.'/www/userOpenClaw.php', true).';'
            .'echo json_encode(array(pmssOpenClawRuntimeReady(), pmssOpenClawStatusRead("/nonexistent", "fallback")));');
        $this->assertSame('[false,"fallback"]', $run['output']);
    }

    public function testOpenClawLauncherUsesSharedPrivateBackgroundCommand(): void
    {
        $home = '/tmp/pmss-fixtur01 home';
        $command = \pmssMediaStackPanelStartCommandBuild($home, 'fixtur01', array('script' => 'bin/install-openclaw',
            'interpreter' => '/usr/bin/php', 'args' => array('install', '--yes'),
            'pid' => '.install-openclaw-web.pid', 'log' => '.install-openclaw.log'));
        $this->assertStringContainsAllStrings(array("HOME='".$home."'", "USER='fixtur01'", 'umask 077',
            'install-openclaw', '--yes', '.install-openclaw-web.pid', '.install-openclaw.log', 'nohup '), $command);
    }

    public function testOpenClawRouteStartsOnlyFromAnAjaxPost(): void
    {
        // A GET (a link, an image, a prefetch) never starts, restarts or stops OpenClaw; open is the one handoff a GET may use.
        $this->pmssWithLegacyAppsRender(function (string $home): void {
            foreach (array('install', 'start', 'restart', 'disable') as $action) {
                $get = $this->pmssAppsEndpointProbe($home, 'apps.php', $action, 'GET', true, array('managed' => 'openclaw'));
                $this->assertStringContainsString('HTTP=405', $get, $action.' by GET');
                $plain = $this->pmssAppsEndpointProbe($home, 'apps.php', $action, 'POST', false, array('managed' => 'openclaw'));
                $this->assertStringContainsString('HTTP=403', $plain, $action.' by a POST that is not from the page');
            }
            $this->assertFalse(is_file($home.'/.install-openclaw-web.pid') || is_file($home.'/.install-openclaw.log'), 'a refused request must start nothing');
            $open = $this->pmssAppsEndpointProbe($home, 'apps.php', 'open', 'GET', false, array('managed' => 'openclaw'));
            $this->assertStringNotContainsString('HTTP=405', $open);
            $this->assertStringNotContainsString('HTTP=403', $open);
        });
    }

    /** Exercise the retained Apps contract on an account awaiting Configure delivery. */
    private function pmssWithLegacyAppsRender(callable $callback)
    {
        return $this->pmssWithCustomerPanelRender(function (string $home, callable $render, string $runRoot) use ($callback) {
            @unlink($home.'/www/configure.php');
            @unlink($home.'/www/configureSettings.php');
            return $callback($home, $render, $runRoot);
        });
    }

    private function pmssRenderLegacyAppsPage(string $page, array $homeFlags, array $expectation): string
    {
        return $this->pmssWithLegacyAppsRender(function (string $home, callable $render) use ($page, $homeFlags, $expectation): string {
            foreach ($homeFlags as $flag) @touch($home.'/'.ltrim((string) $flag, '/'));
            return $render($page, array_merge(array('minBytes' => 5000, 'query' => ''), $expectation))['stdout'];
        });
    }

    public function testMediaSessionStatusRequiresAnInstallerPane(): void
    {
        $parse = '\\pmssCustomerAppsTmuxSessionsParse';
        $this->assertSame(array(), $parse("sonarr|bash\n"));
        $this->assertSame(array('sonarr' => true), $parse('sonarr|cd "$HOME/.bin/Sonarr" && dotnet Sonarr.dll'));
        $this->assertSame(array(), $parse("sonarr|cd \"\$HOME/.bin/Sonarr\" && dotnet Sonarr.dll\nsonarr|bash"));
        $this->assertSame(array(), $parse('other|cd "$HOME/.bin/Sonarr" && dotnet Sonarr.dll'));
        $this->assertSame(array('cloudplow' => true), $parse('cloudplow|python3 "$HOME/.bin/cloudplow/cloudplow/cloudplow.py"'));
    }

    public function testGuivRequiresStayInsideDeliveredSet(): void
    {
        // The panel pages an existing account gets are the ones the updater delivers; none may need a file that only new accounts have.
        $delivered = array_map(static function (string $path): string { return basename($path, '.php'); }, glob($this->pmssSkeletonDelivered().'/www/*.php') ?: array());
        $this->assertTrue(in_array('welcome', $delivered, true) && in_array('scriptsInc', $delivered, true));
        foreach ($delivered as $name) {
            $source = $this->pmssReadRepoFile('etc/skel/www/'.$name.'.php');
            $tokens = token_get_all($source);
            foreach ($tokens as $index => $token) {
                if (!is_array($token) || !in_array($token[0], array(T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE), true)) continue;
                $expression = '';
                for ($next = $index + 1; isset($tokens[$next]) && $tokens[$next] !== ';'; $next++) {
                    $expression .= is_array($tokens[$next]) ? $tokens[$next][1] : $tokens[$next];
                }
                if (preg_match('/__DIR__\s*\.\s*[\'\"]\/([^\'\"]+\.php)[\'\"]/', $expression, $match)) {
                    $this->assertTrue(in_array(substr($match[1], 0, -4), $delivered, true), $name.' requires update-only '.$match[1]);
                    continue;
                }
                // A path built at run time must be checked by the same file before it is included.
                preg_match_all('/\$\w+/', $expression, $variables);
                $this->assertTrue($variables[0] !== array(), $name.' has an unreadable include: '.$expression);
                foreach ($variables[0] as $variable) {
                    $this->assertTrue(preg_match('/(?:is_file|file_exists)\(\s*'.preg_quote($variable, '/').'\b/', $source) === 1,
                        $name.' has an unguarded dynamic include: '.$expression);
                }
            }
        }
        $this->pmssAssertRepoFileContainsString('etc/skel/www/userMediaStackPanel.php', "pmssWelcomeRequireLocalHelper('mediaStackRecoveryCommand.php')");
    }
    public function testWelcomeAndAppsShareRowsAndReadOnlyStatus(): void
    {
        $this->pmssWithLegacyAppsRender(function (string $home, callable $render): void {
            $this->pmssEnsureDir($home.'/.config/jellyfin', 0700);
            $this->pmssWriteFile($home.'/.jellyfinDisable', '');
            $apps = $render('apps.php', ['minBytes' => 4000])['stdout'];
            $welcome = $render('welcome.php', ['minBytes' => 10000])['stdout'];
            preg_match('/<section class="pmss-apps-section".*?<\/section>/s', $apps, $appsSection);
            preg_match('/<section class="pmss-apps-section".*?<\/section>/s', $welcome, $welcomeSection);
            $this->assertTrue(isset($appsSection[0], $welcomeSection[0]));
            $this->assertSame(str_replace('apps.php?status=1', 'welcome.php?status=1', $appsSection[0]), $welcomeSection[0]);
            $this->assertSame(1, substr_count($welcomeSection[0], 'Restart all my services'));

            $appsStatus = $this->pmssDecodeJsonArray($render('apps.php', ['query' => 'status=1', 'minBytes' => 100])['stdout']);
            $welcomeStatus = $this->pmssDecodeJsonArray($render('welcome.php', ['query' => 'status=1', 'minBytes' => 100])['stdout']);
            $this->assertSame($appsStatus, $welcomeStatus);
            $this->assertSame('off', $appsStatus['apps']['jellyfin']['state']);
            $this->assertSame(true, $appsStatus['mediaAppControl']);
        });
    }

    public function testStatusAndTurnOffSeeOwnAndUnselectedClientBuilds(): void
    {
        $this->pmssWithLegacyAppsRender(function (string $home, callable $render): void {
            $path = $home.'/www/scriptsIncAppProcess.php';
            $this->pmssWriteFile($path, str_replace('/home/.pmss/clients/', $home.'/store/', file_get_contents($path)));
            $this->pmssWriteFile($home.'/www/qaBinaries.php', "<?php require __DIR__.'/scriptsInc.php';"
                ." \$d = pmssCustomerManagedAppDefinitions(); echo json_encode([\$d['qBittorrent']['binaries'], \$d['Deluge']['binaries']]);");
            $store = $this->pmssWriteFile($home.'/store/qbittorrent/5.2.4-lt2.0/qbittorrent-nox', 'fixture');
            $own = $this->pmssWriteFile($home.'/bin/qbittorrent/mybuild/qbittorrent-nox', 'fixture');
            $deluged = $this->pmssWriteFile($home.'/store/deluge/2.1.1/bin/deluged', 'fixture');
            $this->pmssEnsureDir($home.'/bin/deluge');
            // The selection points at the own build; the store build may still be running from before.
            $this->pmssCreateSymlinkOrSkip('mybuild', $home.'/bin/qbittorrent/default');
            [$qbittorrent, $deluge] = $this->pmssDecodeJsonArray($render('qaBinaries.php', ['minBytes' => 10])['stdout']);
            foreach (['/usr/bin/qbittorrent-nox', $store, $own] as $binary) $this->assertTrue(in_array($binary, $qbittorrent, true), $binary);
            foreach (['/usr/bin/deluged', $deluged, dirname($deluged).'/deluge-web'] as $binary) $this->assertTrue(in_array($binary, $deluge, true), $binary);
        });
    }

    public function testTransmissionRowNeedsSelectionAndHonoursDisableMarker(): void
    {
        $this->pmssWithLegacyAppsRender(function (string $home, callable $render): void {
            // Keep the real selection validator, replacing only its fixed store root in the copied tree.
            $path = $home.'/www/scriptsIncAppProcess.php';
            $this->pmssWriteFile($path, str_replace('/home/.pmss/clients/', $home.'/store/', file_get_contents($path)));
            $read = function () use ($render): array {
                return $this->pmssDecodeJsonArray($render('apps.php', ['query' => 'status=1', 'minBytes' => 100])['stdout'])['apps'];
            };
            $this->assertFalse(isset($read()['Transmission']));
            $this->pmssEnsureDir($home.'/bin/transmission');
            $store = $this->pmssEnsureDir($home.'/store/transmission/4.1.3');
            $binary = $this->pmssWriteFile($store.'/transmission-daemon', 'fixture daemon');
            $link = $home.'/bin/transmission/default';
            $this->pmssCreateSymlinkOrSkip($store, $link);
            $app = $read()['Transmission'];
            $this->pmssAssertArraySubsetSame(['state' => 'not-running', 'url' => 'transmission/web/', 'endpoint' => 'transmission.php'], $app);
            $this->pmssWriteFile($home.'/.transmissionDisable', '');
            $this->assertSame('off', $read()['Transmission']['state']);
            $html = $render('apps.php', ['minBytes' => 4000])['stdout'];
            $this->assertStringContainsAllStrings(['"Transmission":"transmission.php"', 'data-app="Transmission"'], $html);
            unlink($binary);
            $this->assertFalse(isset($read()['Transmission']));
        });
    }

    public function testTransmissionUsesSharedButtonsAfterDeluge(): void
    {
        $app = ['kind' => 'managed', 'state' => 'running', 'url' => 'transmission/web/'];
        $html = \pmssCustomerAppRowHtmlBuild('Transmission', $app);
        $this->assertStringContainsAllStrings(['href="transmission/web/"', 'Open', 'Restart', 'Turn off'], $html);
        $app['state'] = 'off';
        $this->assertStringContainsString('Turn on', \pmssCustomerAppRowHtmlBuild('Transmission', $app));
        $html = \pmssCustomerAppsSectionHtmlBuild(['apps' => ['Deluge' => $app, 'Transmission' => $app],
            'installed' => false, 'message' => '']);
        $this->assertOrderedStrings(['data-app="Deluge"', 'data-app="Transmission"', 'id="pmss-transfer-apps"'], $html);
        $this->assertSame(1, substr_count($html, 'data-app="Transmission"'));
    }

    public function testHealedWelcomeWorksBeforeUpdateOnlyAppsFilesArrive(): void
    {
        $this->pmssWithLegacyAppsRender(function (string $home, callable $render): void {
            $this->pmssEnsureDir($home.'/.config/jellyfin', 0700);
            $this->pmssWriteFile($home.'/install-media-stack.sh', "#!/bin/sh\nexit 0\n");
            $this->pmssWriteFile($home.'/.bashrc.custom', "# media aliases\n");
            foreach (array('appsRuntime.php', 'mediaStack.php', 'mediaStackRecoveryCommand.php', 'apps.php') as $file) {
                $this->assertTrue(unlink($home.'/www/'.$file));
            }
            $html = $render('welcome.php', ['minBytes' => 10000])['stdout'];
            $this->assertStringContainsAndOmitsStrings(['Your apps', 'Jellyfin'], ['data-action="stop"', 'data-action="log"'], $html);
            $status = $this->pmssDecodeJsonArray($render('welcome.php', ['query' => 'status=1', 'minBytes' => 100])['stdout']);
            $this->pmssAssertArraySubsetSame(['mediaAppControl' => false, 'canRestart' => false], $status);
        });
    }

    public function testSelfHostedCatalogHasExpectedRowsAndAnchors(): void
    {
        $catalog = \pmssAppsCatalogRead();
        $urls = \pmssAppsAllowedUrlsRead();
        $names = array();
        $this->assertTrue($catalog !== array());
        foreach ($catalog as $category => $apps) {
            // Every category links to its own section of an allowed wiki page.
            $this->assertTrue(isset($urls[$category]) && strpos($urls[$category], '#') !== false && strpos($urls[$category], '#') < strlen($urls[$category]) - 1, $category.' needs an allowed wiki URL with an anchor');
            foreach ($apps as $app) {
                $names[] = $app[0];
                $this->assertTrue(is_bool($app[1]));
                $this->assertTrue(is_string($app[2]) && $app[2] !== '');
                $this->assertTrue(is_string($app[3]));
            }
        }
        $this->assertSame(count($names), count(array_unique($names)));
    }

    public function testFreshHomeHasInstallBannerAndOnlyAllowedWikiLinks(): void
    {
        $html = $this->pmssRenderLegacyAppsPage('apps.php', [], ['minBytes' => 4000]);
        $this->assertStringContainsAllStrings(['Media Stack is not installed', 'Install Media Stack',
            'function pmssActionRequest(action, passwordValue)'], $html);
        $wiki = substr($html, strpos($html, 'id="pmss-more-apps"'), strpos($html, 'More from LinuxServer.io') - strpos($html, 'id="pmss-more-apps"'));
        preg_match_all('/href="([^"]+)"[^>]*>Setup guide &#8599;<\/a>/', $wiki, $matches);
        $this->assertSame(array_sum(array_map('count', \pmssAppsCatalogRead())), count($matches[1]), 'every catalog app has one guide link');
        $allowed = array_values(\pmssAppsAllowedUrlsRead());
        foreach ($matches[1] as $href) {
            $this->assertTrue(in_array(html_entity_decode($href, ENT_QUOTES, 'UTF-8'), $allowed, true), $href);
        }
    }

    public function testLsioSnapshotIsFilteredAndHasSafeGuideLinks(): void
    {
        $catalog = require dirname(__DIR__, 4).'/etc/skel/www/appsLsioCatalog.php';
        $this->assertTrue($catalog !== array());
        $names = array_column($catalog, 'name');
        $this->assertFalse(in_array('oscam', $names, true) || in_array('jellyfin', $names, true));
        foreach (array('boinc', 'foldingathome', 'pwndrop') as $excluded) $this->assertFalse(in_array($excluded, $names, true), $excluded);
        foreach (\PMSS_LSIO_EXCLUDED as $excluded) $this->assertFalse(in_array($excluded, $names, true), $excluded);
        // PMSS does not provide Bazarr, so the catalog must list it.
        $this->assertTrue(in_array('bazarr', $names, true));
        foreach ($catalog as $app) {
            $this->assertTrue(strpos($app['guide'], 'https://docs.linuxserver.io/images/docker-') === 0);
            $this->assertTrue(preg_match_all('/./us', $app['description']) <= 120);
            $this->assertSame('lscr.io/linuxserver/'.$app['name'], $app['image']);
        }
        $this->assertSame(count($names), count(array_unique($names)));
        $fixture = array(
            array('name' => 'blender', 'description' => '[Blender] is useful. More text.', 'category' => 'Art', 'stable' => true, 'deprecated' => false),
            array('name' => 'jellyfin', 'description' => 'Already provided.', 'category' => 'Media', 'stable' => true, 'deprecated' => false),
            array('name' => 'old', 'description' => 'Old.', 'category' => 'Other', 'stable' => true, 'deprecated' => true),
            array('name' => 'unstable', 'description' => 'Unstable.', 'category' => 'Other', 'stable' => false, 'deprecated' => false),
        );
        $this->assertSame(array(array('name' => 'blender', 'title' => 'Blender', 'description' => 'Blender is useful.',
            'category' => 'Art', 'image' => 'lscr.io/linuxserver/blender',
            'guide' => 'https://docs.linuxserver.io/images/docker-blender/')), \pmssLsioCatalogBuild($fixture));
    }

    public function testLsioSnapshotWritePublishesOnlyCompleteReadableFiles(): void
    {
        $directory = $this->pmssMakeTempDir('pmss-lsio-write-');
        $target = $directory.'/catalog.php';
        $this->pmssWriteFile($target, 'previous');

        $this->assertTrue(\pmssLsioCatalogWrite($target, '<?php return [];'));
        $this->assertSame('<?php return [];', file_get_contents($target));
        $this->assertSame(0644, fileperms($target) & 0777);

        $this->assertFalse(\pmssLsioCatalogWrite($directory, 'replacement'));
        $this->assertSame(array(), glob($directory.'/.pmss-lsio-*'));
        $this->assertFalse(\pmssLsioCatalogWrite($directory.'/missing/catalog.php', 'replacement'));
        $this->assertSame('<?php return [];', file_get_contents($target));
    }

    public function testMoreAppsRendersOpenWithLsioRowsAndOneSearch(): void
    {
        $html = $this->pmssRenderLegacyAppsPage('apps.php', [], ['minBytes' => 4000]);
        $this->assertStringContainsString('<h2>Find more apps</h2>', $html);
        $this->assertStringNotContainsString('<details>', $html);
        $this->assertStringContainsString('Guides on the Pulsed Media wiki', $html);
        $catalog = require dirname(__DIR__, 4).'/etc/skel/www/appsLsioCatalog.php';
        $this->assertStringContainsString('More from LinuxServer.io ('.count($catalog).')', $html);
        $lsio = substr($html, strpos($html, 'id="pmss-lsio-apps"'));
        $this->assertStringContainsAllStrings(['data-search="thelounge"', 'https://docs.linuxserver.io/images/docker-thelounge/'], $lsio);
        $this->assertStringContainsString('https://docs.linuxserver.io/images/docker-blender/', $html);
        $this->assertSame(count($catalog), substr_count($html, 'data-search="'));
        foreach ($catalog as $app) $this->assertStringContainsString('data-search="'.$app['name'].'"', $html);
        $this->assertSame(1, substr_count($html, 'id="pmss-apps-search"'));
        $this->assertStringContainsString('127.0.0.1:8080:8080', $html);
    }

    public function testMissingLsioCatalogLeavesWikiGuidesAvailable(): void
    {
        $this->pmssWithLegacyAppsRender(function (string $home, callable $render): void {
            @unlink($home.'/www/appsLsioCatalog.php');
            $html = $render('apps.php', ['minBytes' => 4000])['stdout'];
            $this->assertStringContainsString('Guides on the Pulsed Media wiki', $html);
            $this->assertStringNotContainsString('More from LinuxServer.io', $html);
            $this->assertStringContainsString('Find more apps', $html);
        });
    }

    public function testRestartAllIsInResponsivePageHeader(): void
    {
        $html = $this->pmssRenderLegacyAppsPage('apps.php', [], ['minBytes' => 4000]);
        $this->assertSame(1, substr_count($html, '>Restart all my services</button>'));
        $this->assertOrderedStrings(['Restart all my services</button>', '<div class="group">Media Stack</div>'], $html);
    }

    public function testRunningInstallerHidesPartialMediaAppControls(): void
    {
        $this->pmssWithLegacyAppsRender(function (string $home, callable $render): void {
            $this->pmssEnsureDir($home.'/.config/jellyfin', 0700);
            $this->pmssWriteFile($home.'/install-media-stack.sh', "#!/bin/bash\nsleep 10\n:\n");
            \pmssFrontendShellExec(\pmssMediaStackPanelStartCommandBuild($home, 'renderuser'));
            // The installer stand-in starts in the background; wait for it to be live (needs bash, nohup and sleep) instead of trusting one read.
            $pid = 0;
            for ($i = 0; $i < 100 && !($pid > 1 && \pmssMediaStackPanelPidRunning($home, $pid)); $i++) {
                usleep(100000);
                $pid = (int) \pmssMediaStackPanelPidRead($home);
            }
            try {
                $this->assertTrue($pid > 1 && \pmssMediaStackPanelPidRunning($home, $pid), 'the installer stand-in did not start within 10 s (needs bash, nohup and sleep)');
                $html = $render('apps.php', ['minBytes' => 4000])['stdout'];
                $media = substr($html, strpos($html, 'id="pmss-media-apps"'));
                $media = substr($media, 0, strpos($media, '<div class="group">Torrent clients</div>'));
                $this->assertStringContainsString('data-installing="1"', $media);
                $this->assertSame(1, substr_count($media, 'class="row"'));
                $this->assertStringContainsAndOmitsStrings(['Installing the media stack…', 'Media stack install is running.'],
                    ['data-app=', 'data-action=', 'id="pmss-start-all"'], $media);
                $status = $this->pmssDecodeJsonArray($render('apps.php', ['query' => 'status=1', 'minBytes' => 100])['stdout']);
                $this->assertTrue($status['poll']);
                $this->assertStringContainsString('Installing the media stack…', $status['mediaHtml']);
                $this->assertFalse(isset($status['rows']['jellyfin']));
            } finally {
                if ($pid > 1 && function_exists('posix_kill')) {
                    @posix_kill($pid, SIGTERM);
                }
            }
        });
    }

    public function testAppsSectionRowsKeepLaterGroupsNested(): void
    {
        $status = array('installed' => false, 'poll' => false, 'message' => '',
            'canStart' => true, 'canRestart' => false, 'mediaAppControl' => true,
            'apps' => array(
                'rtorrent' => array('state' => 'running', 'kind' => 'rtorrent', 'url' => ''),
                'qBittorrent' => array('state' => 'off', 'kind' => 'managed', 'url' => ''),
                'Deluge' => array('state' => 'not-running', 'kind' => 'managed', 'url' => ''),
                'rclone' => array('state' => 'running', 'kind' => 'managed', 'url' => ''),
                'lighttpd' => array('state' => 'running', 'kind' => 'web', 'url' => ''),
            ));
        foreach (array('not installed', 'installing', 'installed') as $state) {
            $status['poll'] = $state === 'installing';
            $status['installed'] = $state === 'installed';
            if ($status['installed']) {
                $status['apps']['jellyfin'] = array('state' => 'not-running', 'kind' => 'media', 'url' => '');
            }
            $html = \pmssCustomerAppsSectionHtmlBuild($status);
            $this->assertSame(substr_count($html, '<div'), substr_count($html, '</div>'), $state.' div balance');

            $document = new \DOMDocument();
            $this->assertTrue(@$document->loadHTML($html), $state.' HTML parse');
            $xpath = new \DOMXPath($document);
            $nested = $xpath->query('//*[@id="pmss-torrent-apps"]/ancestor::section[contains(concat(" ", normalize-space(@class), " "), " pmss-apps-section ")]');
            $this->assertSame(1, $nested->length, $state.' Torrent clients inside Apps section');
        }
    }

    public function testFailedInstallRestoresMessageAndInstallButton(): void
    {
        $this->pmssWithLegacyAppsRender(function (string $home, callable $render): void {
            $this->pmssWriteFile($home.'/.install-media-stack.log', "[ERR ] Download failed\n");
            $html = $render('apps.php', ['minBytes' => 4000])['stdout'];
            $this->assertStringContainsAndOmitsStrings(['A previous web install stopped before completion.', '>Install Media Stack</button>'],
                ['Installing the media stack…'], $html);
        });
    }

    public function testRenderedHandlersHaveNoEscapedQuotesAndWebServerIsRunning(): void
    {
        $this->pmssWithLegacyAppsRender(function (string $home, callable $render): void {
            foreach (array(false, true) as $installed) {
                if ($installed) $this->pmssEnsureDir($home.'/.config/jellyfin', 0700);
                $html = $render('apps.php', ['minBytes' => 4000])['stdout'];
                preg_match_all('/\bon[a-z]+\s*=\s*(["\'])(.*?)\1/is', $html, $handlers);
                $this->assertTrue(count($handlers[2]) > 0);
                foreach ($handlers[2] as $handler) $this->assertStringNotContainsString("\\'", $handler);
                $webRow = substr($html, strpos($html, 'data-app="lighttpd"'), 500);
                $this->assertStringContainsString('<span class="pill p-run">Running</span>', $webRow);
                $this->assertSame(1, substr_count($webRow, 'data-action="restart"'));
                if ($installed) $this->assertStringContainsString('id="pmss-start-all" data-bulk-action="start-stopped"', $html);
            }
        });
    }

    public function testInstalledStackRendersRuntimeRowsAndSecurityState(): void
    {
        $this->pmssWithLegacyAppsRender(function (string $home, callable $render): void {
            $this->pmssEnsureDir($home.'/.config/jellyfin', 0700);
            $this->pmssEnsureDir($home.'/.config/radarr', 0700);
            $this->pmssWriteFile($home.'/.radarrDisable', '');
            $this->pmssWriteFile($home.'/.media-stack-status.json', json_encode(array(
                'state' => 'degraded', 'apps' => array(
                    'jellyfin' => array('state' => 'running'),
                    'radarr' => array('state' => 'stopped'),
                    'sonarr' => array('state' => 'failed'),
                ),
            )));
            $html = $render('apps.php', ['minBytes' => 4000])['stdout'];
            $this->assertStringNotContainsString('Media Stack is not installed', $html);
            $this->assertStringContainsAllStrings(['Stream your library to TV, phone and browser', '>Not running</span>',
                '>Stopped by you</span>', 'No login set', 'data-action="start">Start</button>', 'data-action="log">Show log</button>'], $html);
        });
    }

    public function testActionsUseExistingCustomerEndpointsOnly(): void
    {
        // ADR 0016: the customer tree never reaches into the operator tree.
        $this->assertStringNotContainsString('/scripts/', $this->pmssReadRepoFile('etc/skel/www/apps.php'));
    }

    public function testLiveStatusJsonAndBoundedEscapedLog(): void
    {
        $this->pmssWithLegacyAppsRender(function (string $home, callable $render): void {
            $this->pmssEnsureDir($home.'/.config/jellyfin', 0700);
            $this->pmssWriteFile($home.'/.jellyfinDisable', '');
            $status = $this->pmssDecodeJsonArray($render('apps.php', array('query' => 'status=1', 'minBytes' => 100))['stdout']);
            $this->assertSame('off', $status['apps']['jellyfin']['state']);
            $this->assertSame('running', $status['apps']['lighttpd']['state']);
            $this->assertStringContainsString('<span class="pill p-run">Running</span>', $status['rows']['lighttpd']);
            $this->assertTrue(isset($status['apps']['jellyfin']['security']));
            $this->assertStringContainsString('Stopped by you', $status['rows']['jellyfin']);
            $this->pmssWriteRelativeFile($home, '.config/jellyfin/log/jellyfin.log', str_repeat("<script>\n", 25));
            $log = \pmssAppsLogTailRead($home, 'jellyfin');
            $this->assertSame(20, count(explode("\n", $log)));
            $this->assertStringNotContainsString('<script>', $log);
            $this->assertStringContainsString('&lt;script&gt;', $log);
            $this->pmssWriteRelativeFile($home, '.config/jellyfin/log/jellyfin.log', str_repeat('x', 800));
            $this->assertSame(300, strlen(\pmssAppsLogTailRead($home, 'jellyfin')));
        });
    }

    public function testNativeProbeExcludesSameNamedContainerBinary(): void
    {
        $root = $this->pmssMakeTempDir('pmss-native-proc-');
        $native = $root.'/usr/bin/qbittorrent-nox';
        $container = $root.'/overlay/bin/qbittorrent-nox';
        $this->pmssWriteFile($native, 'native');
        $this->pmssWriteFile($container, 'container');
        $this->pmssWriteSymlinks($root.'/proc/self', ['ns/mnt' => 'mnt:[host]']);
        foreach (array(123 => 'mnt:[host]', 456 => 'mnt:[guest]', 555 => 'mnt:[guest]') as $pid => $namespace) {
            $this->pmssWriteSymlinks($root.'/proc/'.$pid, ['ns/mnt' => $namespace,
                'exe' => $pid === 456 ? $container : $native]);
        }
        $this->assertSame(array(123), \pmssCustomerNativePidsRead(array($native), $root.'/proc', fileowner($root.'/proc/123')));
        $this->assertSame(array(), \pmssCustomerNativePidsRead(array($native), $root.'/proc', -1));
        $signals = array();
        $sent = \pmssCustomerNativeSignal(array($native), 15, $root.'/proc', fileowner($root.'/proc/123'),
            static function ($pid, $signal) use (&$signals): bool { $signals[] = array($pid, $signal); return true; });
        $this->assertSame(1, $sent);
        $this->assertSame(array(array(123, 15)), $signals);
        $python = $this->pmssWriteFile($root.'/usr/bin/python3', 'interpreter');
        $deluged = $this->pmssWriteFile($root.'/usr/bin/deluged', '#!'.$python."\n");
        $guestPython = $this->pmssWriteFile($root.'/overlay/bin/python3', 'guest interpreter');
        foreach (array(789 => $python, 999 => $guestPython) as $pid => $exe) {
            $this->pmssWriteSymlinks($root.'/proc/'.$pid, [
                'ns/mnt' => $pid === 789 ? 'mnt:[host]' : 'mnt:[guest]', 'exe' => $exe]);
            $this->pmssWriteFile($root.'/proc/'.$pid.'/cmdline', $exe."\0".$deluged."\0");
        }
        $this->assertSame(array(789), \pmssCustomerNativePidsRead(array($deluged), $root.'/proc', fileowner($root.'/proc/789')));
    }

    public function testNativePidsMatchDelugeWebAfterItRenamesItsCommandLine(): void
    {
        // deluge-web replaces its command line with "deluge-web" and NUL padding (setproctitle), so argv[1] is gone.
        $root = $this->pmssMakeTempDir('pmss-native-proctitle-');
        $python = $this->pmssWriteFile($root.'/usr/bin/python3', 'interpreter');
        $otherPython = $this->pmssWriteFile($root.'/usr/bin/python3-other', 'other interpreter');
        $web = $this->pmssWriteFile($root.'/usr/bin/deluge-web', '#!'.$python."\n");
        $this->pmssWriteSymlinks($root.'/proc/self', ['ns/mnt' => 'mnt:[host]']);
        $cases = array(
            301 => array($python, "deluge-web".str_repeat("\0", 40), 'mnt:[host]'),
            302 => array($python, "deluge-webx".str_repeat("\0", 40), 'mnt:[host]'),
            303 => array($python, "deluge-web\0--port\0", 'mnt:[host]'),
            304 => array($otherPython, "deluge-web".str_repeat("\0", 40), 'mnt:[host]'),
            305 => array($python, "deluge-web".str_repeat("\0", 40), 'mnt:[guest]'),
        );
        foreach ($cases as $pid => list($exe, $cmdline, $namespace)) {
            $this->pmssWriteSymlinks($root.'/proc/'.$pid, ['ns/mnt' => $namespace, 'exe' => $exe]);
            $this->pmssWriteFile($root.'/proc/'.$pid.'/cmdline', $cmdline);
        }
        $this->assertSame(array(301), \pmssCustomerNativePidsRead(array($web), $root.'/proc', fileowner($root.'/proc/301')));
    }

    public function testEveryStateEndpointRejectsGetAndAcceptsAjaxPostGate(): void
    {
        $this->pmssWithLegacyAppsRender(function (string $home): void {
            foreach (array('qbittorrent.php', 'deluge.php', 'transmission.php', 'rclone.php', 'slskd.php', 'copyparty.php', 'rtorrentRestart.php',
                'lighttpdRestart.php', 'mediaStack.php') as $endpoint) {
                $action = $endpoint === 'mediaStack.php' ? 'app-stop' : 'unknown';
                $get = $this->pmssAppsEndpointProbe($home, $endpoint, $action, 'GET', true);
                $this->assertStringContainsString('HTTP=405', $get, $endpoint);
                $plainPost = $this->pmssAppsEndpointProbe($home, $endpoint, $action, 'POST', false);
                $this->assertStringContainsString('HTTP=403', $plainPost, $endpoint);
                $post = $this->pmssAppsEndpointProbe($home, $endpoint, $action, 'POST', true);
                $this->assertStringNotContainsString('HTTP=405', $post, $endpoint);
                $this->assertStringNotContainsString('HTTP=403', $post, $endpoint);
            }
        });
    }

    public function testRtorrentRestartRejectsMissingAndEmptyActions(): void
    {
        $this->pmssWithLegacyAppsRender(function (string $home): void {
            $marker = $home.'/www/.rtorrentRestart';
            foreach (array(null, '', 'unknown') as $action) {
                $post = $this->pmssAppsEndpointProbe($home, 'rtorrentRestart.php', $action, 'POST', true);
                $this->assertStringContainsString('HTTP=400', $post);
                $this->assertFalse(is_file($marker));
            }
        });
    }

    public function testRtorrentRestartRunsTheConsumerWithoutAUserCronLine(): void
    {
        $this->pmssWithLegacyAppsRender(function (string $home): void {
            // Stand-in consumer: proves the panel ran it from the account home and saw the marker.
            $this->pmssWriteFile($home.'/.rtorrentRestart.php', '<?php if (is_file("www/.rtorrentRestart")) { unlink("www/.rtorrentRestart"); file_put_contents("restart-ran", "ok"); }');
            foreach (array('restart', 'start') as $action) {
                @unlink($home.'/restart-ran');
                $post = $this->pmssAppsEndpointProbe($home, 'rtorrentRestart.php', $action, 'POST', true);
                $this->assertStringContainsString('HTTP=200', $post, $action);
                for ($i = 0; $i < 300 && !is_file($home.'/restart-ran'); $i++) usleep(100000);
                $this->assertTrue(is_file($home.'/restart-ran'), $action.' did not run the restart consumer');
                $this->assertFalse(is_file($home.'/www/.rtorrentRestart'), $action.' left the marker unconsumed');
            }
        });
    }

    public function testEveryPanelPhpFileReachesExistingAccountsOnUpdate(): void
    {
        // Existing accounts only receive what the updater delivers; a file it leaves out keeps its creation-time copy forever.
        $home = $this->pmssSkeletonDelivered();
        $skel = dirname(__DIR__, 4).'/etc/skel/';
        $shipped = glob($skel.'www/*.php') ?: array();
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($skel.'bin', \FilesystemIterator::SKIP_DOTS)) as $file) $shipped[] = $file->getPathname();
        $this->assertTrue(count($shipped) > 1);
        $wrong = array();
        foreach ($shipped as $path) {
            $relative = substr($path, strlen($skel));
            $copy = $home.'/'.$relative;
            if (!is_file($copy) || file_get_contents($copy) !== file_get_contents($path) || (strpos($relative, 'bin/') === 0 && !is_executable($copy))) $wrong[] = $relative;
        }
        $this->assertSame(array(), $wrong);
    }

    /** Run the updater's own skeleton delivery for a fresh account home and return that home. */
    private function pmssSkeletonDelivered(): string
    {
        $user = $this->pmssCurrentOwner();
        $this->assertTrue($user !== '', 'the delivery needs a real account to own the files');
        $homeRoot = realpath($this->pmssMakeTrackedHomeRoot('pmss-skel-delivery-'));
        $home = $homeRoot.'/'.$user;
        $this->pmssEnsureDir($home);
        $lib = dirname(__DIR__, 2);
        $run = $this->pmssExecInlinePhp('require_once '.var_export($lib.'/update.php', true).';'.implode('', array_map(static function (string $file) use ($lib): string {
                return ' require_once '.var_export($lib.'/update/users/'.$file, true).';';
            }, array('filesystem.php', 'context.php', 'webRootReconcile.php', 'rootStageDelivery.php')))
            .'pmssUserApplySkeletonFiles(array("user" => '.var_export($user, true).', "home" => '.var_export($home, true).'));',
            array('PMSS_SKEL_DIR' => dirname(__DIR__, 4).'/etc/skel', 'PMSS_HOME_DIR' => $homeRoot));
        $this->assertSame(0, $run['rc'], $run['output']);
        return $home;
    }
    public function testWelcomeStillRendersControlsUsingPostRequests(): void
    {
        $html = $this->pmssRenderLegacyAppsPage('welcome.php', array(), array('minBytes' => 10000));
        $this->assertStringContainsAllStrings(['rtorrentRestart.php', 'lighttpdRestart.php?action=confirm-restart'], $html);
    }

    public function testAppsShowsUpdatingNoticeWhenGuivHelperIsOld(): void
    {
        $this->pmssWithLegacyAppsRender(function (string $home, callable $render, string $runRoot): void {
            // A healed, older scriptsInc.php may lack helpers used by a newer apps.php.
            $this->pmssWriteFile($home.'/www/scriptsInc.php', "<?php\n");
            $bootstrap = $runRoot.'/php-cli-bootstrap.php';
            file_put_contents($bootstrap, "register_shutdown_function(function () { echo ' HTTP='.(http_response_code() ?: 200); });\n", FILE_APPEND);
            $result = $render('apps.php', array('minBytes' => 100));
            $this->assertSame(0, $result['rc']);
            $this->assertStringContainsAllStrings(['The Apps page is being updated on this server. Reload it in a few minutes.', 'HTTP=200'], $result['stdout']);
        });
    }

    public function testStatsShowsUpdatingNoticeBeforeUpdateOnlyHelperArrives(): void
    {
        $this->pmssWithLegacyAppsRender(function (string $home, callable $render, string $runRoot): void {
            $this->assertTrue(unlink($home.'/www/statsHelpers.php'));
            file_put_contents($runRoot.'/php-cli-bootstrap.php',
                "register_shutdown_function(function () { echo ' HTTP='.(http_response_code() ?: 200); });\n", FILE_APPEND);
            $result = $render('stats.php', array('minBytes' => 80));
            $this->pmssAssertArraySubsetSame(['rc' => 0, 'stderr' => ''], $result);
            $this->assertSame('The Info page is being updated on this server. Reload it in a few minutes. HTTP=200',
                $result['stdout']);
        });
    }

    public function testAppsFeedsAnswerUpdatingWhenGuivHelperIsOld(): void
    {
        $this->pmssWithLegacyAppsRender(function (string $home, callable $render, string $runRoot): void {
            $this->pmssWriteFile($home.'/www/scriptsInc.php', "<?php\n");
            file_put_contents($runRoot.'/php-cli-bootstrap.php',
                "register_shutdown_function(function () { echo ' HTTP='.(http_response_code() ?: 200); });\n", FILE_APPEND);
            foreach (array('status=1', 'log=sonarr') as $query) {
                $result = $render('apps.php', array('query' => $query, 'minBytes' => 100));
                $this->pmssAssertArraySubsetSame(['rc' => 0, 'stderr' => ''], $result);
                $this->assertSame('{"updating":true,"message":"The Apps page is being updated on this server. Reload it in a few minutes."} HTTP=503',
                    $result['stdout']);
            }
        });
    }

    public function testLegacyToggleShellCommandsStillRunForAjaxPost(): void
    {
        $root = $this->pmssMakeTempDir('pmss-toggle-legacy-');
        $marker = $root.'/enabled';
        $disabled = $root.'/disabled';
        $restarted = $root.'/restarted';
        $started = $root.'/started';
        $source = '<?php require '.var_export($this->pmssRepoPath('etc/skel/www/scriptsInc.php'), true).';'
            .'$_SERVER["REQUEST_METHOD"]="POST"; $_SERVER["HTTP_X_REQUESTED_WITH"]="XMLHttpRequest";'
            .'$marker='.var_export($marker, true).';'
            .'$start=static function () { file_put_contents('.var_export($started, true).', "yes"); };'
            .'file_put_contents($marker, "on");'
            .'$_POST["action"]="disable";'
            .'pmssFrontendToggleAction($marker, $start, '.var_export('printf disabled > '.escapeshellarg($disabled), true).', '.var_export('printf restarted > '.escapeshellarg($restarted), true).');'
            .'$_POST["action"]="restart";'
            .'pmssFrontendToggleAction($marker, $start, '.var_export('printf disabled > '.escapeshellarg($disabled), true).', '.var_export('printf restarted > '.escapeshellarg($restarted), true).');';
        $script = $this->pmssWriteFile($root.'/toggle.php', $source);
        $result = $this->pmssExecArgvCommand([PHP_BINARY, $script]);
        $this->assertSame(0, $result['rc'], $result['output']);
        $this->assertFalse(is_file($marker));
        $this->assertSame('disabled', file_get_contents($disabled));
        $this->assertSame('restarted', file_get_contents($restarted));
        $this->assertSame('yes', file_get_contents($started));
    }

    public function testToggleStartRejectsUnwritableMarker(): void
    {
        $root = $this->pmssMakeTempDir('pmss-toggle-marker-');
        $source = '<?php require '.var_export($this->pmssRepoPath('etc/skel/www/scriptsInc.php'), true).';'
            .'$_SERVER["REQUEST_METHOD"]="POST"; $_SERVER["HTTP_X_REQUESTED_WITH"]="XMLHttpRequest";'
            .'$_POST["action"]="start";'
            .'pmssFrontendToggleAction('.var_export($root, true).', static function () { echo "started"; }, "true");'
            .'echo "HTTP=".http_response_code();';
        $script = $this->pmssWriteFile($root.'/toggle.php', $source);
        $result = $this->pmssExecArgvCommand([PHP_BINARY, $script]);

        $this->assertSame(0, $result['rc'], $result['output']);
        $this->assertStringContainsString('HTTP=500', $result['output']);
        $this->assertStringNotContainsString('started', $result['output']);
    }

    private function pmssAppsEndpointProbe(string $home, string $endpoint, ?string $action, string $method, bool $ajax, array $query = array()): string
    {
        $php = '$_GET='.var_export($query, true).';'
            .'$_SERVER["REQUEST_METHOD"]='.var_export($method, true).';'
            .'$_SERVER["HTTP_X_REQUESTED_WITH"]='.var_export($ajax ? 'XMLHttpRequest' : '', true).';'
            .($action === null ? '' : '$_GET["action"]='.var_export($action, true).';')
            .'register_shutdown_function(function(){echo "HTTP=".(http_response_code() ?: 200);});'
            .'require '.var_export($home.'/www/'.$endpoint, true).';';
        $command = 'cd '.escapeshellarg($home.'/www').' && '.$this->pmssBuildInlinePhpCommand($php);
        $result = $this->pmssExecShellCommand($command);
        $this->assertSame(0, $result['rc'], $result['output']);
        return $result['output'];
    }
}
