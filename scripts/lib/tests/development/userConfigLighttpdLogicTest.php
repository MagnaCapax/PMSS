<?php
namespace PMSS\Tests;

require_once dirname(__DIR__, 3).'/util/userConfigLighttpd.php';

class UserConfigLighttpdLogicTest extends TestCase
{
    public function testMemoryClampBounds(): void
    {
        $this->assertEquals(125, \pmssClampMemoryLimit(50));
        $this->assertEquals(512, \pmssClampMemoryLimit(512));
        $this->assertEquals(1024, \pmssClampMemoryLimit(5000));
    }

    public function testProcessPlanFollowsCpuQuota(): void
    {
        $plan = \pmssComputePhpProcessPlan(100);
        $this->assertEquals(1, $plan['max_procs']);
        $this->assertEquals(6, $plan['children']);
        $this->assertEquals(6, $plan['totalThreads']);

        $planHigh = \pmssComputePhpProcessPlan(250);
        $this->assertEquals(2, $planHigh['max_procs']);
        $this->assertEquals(12, $planHigh['totalThreads']);
    }

    public function testProcessPlanCapsHighQuotaAtEightPhpProcessGroups(): void
    {
        $plan = \pmssComputePhpProcessPlan(1200);

        $this->assertEquals(8, $plan['max_procs']);
        $this->assertEquals(6, $plan['children']);
        $this->assertEquals(48, $plan['totalThreads']);
    }

    public function testCpuQuotaLegacy85UsesThreadBasedDefault(): void
    {
        // Force a deterministic CPU thread count for the calculation.
        putenv('PMSS_TOTAL_CPU_THREADS=8');
        $props = ['CPUQuota' => '85%'];
        $policy = ['cpuQuotaPercent' => 85];

        $quota = \pmssExtractCpuQuotaPercent($props, $policy);
        // 8 logical threads × 85% = 680% effective quota.
        $this->assertEquals(680, $quota);
    }

    public function testCpuQuotaExplicitValuePreservedWhenNonLegacy(): void
    {
        putenv('PMSS_TOTAL_CPU_THREADS=8');
        $props = ['CPUQuota' => '250%'];
        $policy = ['cpuQuotaPercent' => 85];

        $quota = \pmssExtractCpuQuotaPercent($props, $policy);
        $this->assertEquals(250, $quota);
    }

    public function testCpuQuotaDerivesFromPerSecondValueWhenDirectQuotaMissing(): void
    {
        putenv('PMSS_TOTAL_CPU_THREADS=8');
        $props = [
            'CPUQuotaPerSecUSec' => '50000',
            'CPUQuotaPeriodUSec' => '100000',
        ];
        $policy = ['cpuQuotaPercent' => 85];

        $quota = \pmssExtractCpuQuotaPercent($props, $policy);
        $this->assertEquals(5, $quota);
    }

    public function testCpuQuotaFallsBackToThreadsWhenMissing(): void
    {
        putenv('PMSS_TOTAL_CPU_THREADS=4');
        $props = [];
        $policy = [];

        $quota = \pmssExtractCpuQuotaPercent($props, $policy);
        // 4 logical threads × 85% = 340% effective quota.
        $this->assertEquals(340, $quota);
    }

    public function testParseSizeToMiB(): void
    {
        $this->assertEquals(500, \pmssParseSizeToMiB('524288000'));
        $this->assertEquals(500, \pmssParseSizeToMiB('500M'));
        $this->assertEquals(1, \pmssParseSizeToMiB('1024K'));
    }

    public function testClampLighttpdBandwidthLimits(): void
    {
        $template = "connection.kbytes-per-second = 204800\nserver.kbytes-per-second = 409600\n";
        $clamped = \pmssClampLighttpdBandwidthLimits($template);
        $this->assertStringContainsAllStrings([
            'connection.kbytes-per-second = 0',
            'server.kbytes-per-second = 0',
        ], $clamped);

        $templateOk = "connection.kbytes-per-second = 1024\nserver.kbytes-per-second = 65535\n";
        $clampedOk = \pmssClampLighttpdBandwidthLimits($templateOk);
        $this->assertStringContainsAllStrings([
            'connection.kbytes-per-second = 1024',
            'server.kbytes-per-second = 65535',
        ], $clampedOk);

        $templateComment = "server.kbytes-per-second = 2048 # keep\n";
        $clampedComment = \pmssClampLighttpdBandwidthLimits($templateComment);
        $this->assertStringContainsString('server.kbytes-per-second = 2048 # keep', $clampedComment);
    }

    public function testShouldConfigureLighttpdSkipsNonExistingHome(): void
    {
        $this->assertFalse(\pmssShouldConfigureLighttpdForHome('/tmp/pmss-nonexistent-home'));
    }

    public function testShouldConfigureLighttpdSkipsSuspendedUsers(): void
    {
        $home = $this->pmssMakeUserHomeTree('pmss-lighttpd-suspended-', 'www-disabled', 'user');

        $this->assertFalse(\pmssShouldConfigureLighttpdForHome($home));
    }

    public function testShouldConfigureLighttpdSkipsMissingWebRoot(): void
    {
        $home = $this->pmssMakeUserHomeTree('pmss-lighttpd-missing-www-', '', 'user');

        $this->assertFalse(\pmssShouldConfigureLighttpdForHome($home));
    }

    public function testShouldConfigureLighttpdRequiresRtorrentConfig(): void
    {
        $home = $this->pmssMakeUserHomeTree('pmss-lighttpd-rtorrent-', 'www', 'user');

        $this->assertFalse(\pmssShouldConfigureLighttpdForHome($home));

        // Add .rtorrent.rc and expect the helper to allow configuration.
        $this->pmssWriteFile($home.'/.rtorrent.rc', "dummy");
        $this->assertTrue(\pmssShouldConfigureLighttpdForHome($home));
    }

    public function testStripLighttpdWebdavConfigRemovesManagedBlock(): void
    {
        $template = <<<'LIGHTTPD'
server.modules = (
  "mod_access",
  "mod_webdav",
)

# PMSS_WEBDAV_BEGIN
$HTTP["url"] =~ "^/webdav-user($|/)" {
    webdav.activate = "enable"
    webdav.sqlite-db-name = "/home/user/.lighttpd/webdav.lock.db"
}
# PMSS_WEBDAV_END
LIGHTTPD;

        $stripped = \pmssStripLighttpdWebdavConfig($template);
        $this->assertStringContainsAndOmitsStrings([], ['webdav.activate', 'PMSS_WEBDAV_BEGIN'], $stripped);
        $this->assertStringContainsAllStrings(['mod_webdav', '#"mod_webdav",'], $stripped);
    }

    public function testAtomicWriteFileRejectsSymlinkTarget(): void
    {
        $root = $this->pmssMakeTempDir('pmss-lighttpd-write-');
        $realPath = $root.'/real.conf';
        $linkPath = $root.'/link.conf';
        $this->pmssWriteFile($realPath, 'original');
        symlink($realPath, $linkPath);

        $this->assertFalse(\pmssAtomicWriteFile($linkPath, 'updated'));
        $this->assertEquals('original', file_get_contents($realPath));
    }

    public function testWriteUserFileWritesContentAndMode(): void
    {
        $root = $this->pmssMakeTempDir('pmss-lighttpd-write-');
        $path = $root.'/custom.conf';
        $owner = $this->pmssCurrentOwner();

        $this->assertTrue(\pmssWriteUserFile($path, 'server.modules = ()', $owner, 0640));
        $this->assertEquals('server.modules = ()', file_get_contents($path));
        $this->assertEquals(0640, fileperms($path) & 0777);
    }

    public function testPhpIniSyncKeepsOtherDirectivesAndAccountOwnership(): void
    {
        $home = $this->pmssMakeTempDir('pmss-php-ini-home-');
        $path = $this->pmssWriteFile($home.'/.lighttpd/php.ini', "memory_limit = 128M\n; keep this line\n");
        $reason = null;
        $owner = $this->pmssCurrentOwner();

        $this->assertTrue(\pmssLighttpdSyncPhpIni($path, $owner, 256, $reason));
        $updated = file_get_contents($path);
        $this->assertStringContainsAllStrings([
            "memory_limit = 256M\n", '; keep this line', 'upload_tmp_dir = /home/'.$owner.'/.lighttpd/upload',
        ], $updated);
        $this->assertSame('', $reason);
        $this->assertSame(0640, fileperms($path) & 0777);
        $this->assertSame(posix_geteuid(), fileowner($path));
    }

    public function testPhpIniAccountWriterRejectsLinkedAndMultiplyLinkedEntries(): void
    {
        $home = $this->pmssMakeTempDir('pmss-php-ini-link-');
        $this->pmssEnsureDir($home.'/.lighttpd');
        $path = $home.'/.lighttpd/php.ini';
        $outside = $this->pmssWriteFile($home.'/outside', 'keep');
        symlink($outside, $path);
        $this->assertFalse(\pmssLighttpdPhpIniWrite($path, $this->pmssCurrentOwner(), 'new'));
        $this->assertSame('keep', file_get_contents($outside));

        unlink($path);
        link($outside, $path);
        $this->assertFalse(\pmssLighttpdPhpIniWrite($path, $this->pmssCurrentOwner(), 'new'));
        $this->assertSame('keep', file_get_contents($outside));
    }

    public function testProxyPortEnsureRejectsSymlinkTarget(): void
    {
        $root = $this->pmssMakeTempDir('pmss-lighttpd-proxy-port-');
        $realPath = $root.'/real-port';
        $linkPath = $root.'/rclone-port';
        $this->pmssWriteFile($realPath, '1234');
        symlink($realPath, $linkPath);

        $ports = \pmssLighttpdProxyPortsEnsure(['rclone' => $linkPath]);

        $this->assertEquals(0, $ports['rclone']);
        $this->assertEquals('1234', file_get_contents($realPath));
    }

    public function testProxyPortEnsurePersistsMissingPortInsideRange(): void
    {
        $root = $this->pmssMakeTempDir('pmss-lighttpd-proxy-port-');
        $path = $root.'/rclone-port';

        $ports = \pmssLighttpdProxyPortsEnsure(['rclone' => $path]);

        $this->assertTrue(\pmssNetworkPortInRange($ports['rclone'], 1024, 65500));
        $this->assertEquals((string) $ports['rclone'], file_get_contents($path));
    }

    public function testUserConfigEntryPointKeepsLighttpdApplyHelperWiring(): void
    {
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/util/userConfigLighttpd.php', [
            "require_once dirname(__DIR__).'/lib/lighttpd/userConfigApply.php';",
        ], [
            "require_once dirname(__DIR__).'/lib/lighttpd/delugeWebConf.php';",
            "require_once dirname(__DIR__).'/lib/lighttpd/proxyFragments.php';",
            "require_once dirname(__DIR__).'/lib/lighttpd/resourcePlan.php';",
            "require_once dirname(__DIR__).'/lib/lighttpd/userDirectoriesPrepare.php';",
            "require_once dirname(__DIR__).'/lib/lighttpd/configRender.php';",
        ]);
    }

    public function testPhpIniContentRendererKeepsExistingDirectivesStable(): void
    {
        $updated = \pmssLighttpdApplyPhpIniContent(
            "; Keep this comment\n[PHP]\nengine = On\nmemory_limit = 64M\n; upload_tmp_dir = /tmp\n; error_log = php_errors.log\n;session.upload_progress.enabled = On\n",
            'fixtureacct',
            512
        );

        $this->assertSame(
            "; Keep this comment\n[PHP]\nengine = On\nmemory_limit = 512M\nupload_tmp_dir = /home/fixtureacct/.lighttpd/upload\nerror_log = /home/fixtureacct/.lighttpd/error.log\nsession.upload_progress.enabled = Off\n",
            $updated
        );
    }

    public function testLighttpdTemplatePassesPerUserPhpIniInBinPath(): void
    {
        $template = $this->pmssReadRepoFile('etc/seedbox/config/template.lighttpd');
        $rendered = \pmssLighttpdRenderUserConfig(
            $template,
            'fixtureacct',
            31234,
            0,
            0,
            ['maxProcs' => 2, 'children' => 6]
        );

        $this->assertStringContainsAndOmitsStrings([
            '"bin-path"              => "/usr/bin/php-cgi -c /home/fixtureacct/.lighttpd/php.ini",',
            '$HTTP["url"] =~ "(?i)^/jellyfin(/(emby|mediabrowser))?/System/(Restart|Shutdown)" {' . "\n" .
            '    url.access-deny = ( "" )' . "\n" .
            '}',
        ], ['"bin-args"'], $rendered);
    }

    public function testFastcgiSpawnLoadMatchesWorkerPoolAcrossResourcePlans(): void
    {
        $template = $this->pmssReadRepoFile('etc/seedbox/config/template.lighttpd');
        foreach ([[1, 1], [2, 2], [3, 6], [8, 6], [4, 12]] as $plan) {
            $resources = ['maxProcs' => $plan[0], 'children' => $plan[1]];
            $rendered = \pmssLighttpdRenderUserConfig($template, 'fixtureacct', 31234, 0, 0, $resources);
            // The spawn heuristic follows worker capacity without changing process limits.
            foreach (['max-procs' => $plan[0], 'min-procs' => 1, 'max-load-per-proc' => $plan[1],
                'PHP_FCGI_CHILDREN' => $plan[1], 'PHP_FCGI_MAX_REQUESTS' => 5000] as $key => $value) {
                $this->assertSame(1, preg_match('/"'.$key.'"\s*=>\s*"?([0-9]+)"?/', $rendered, $matches));
                $this->assertSame((string) $value, $matches[1]);
            }
            $this->assertSame($rendered, \pmssLighttpdRenderUserConfig($rendered, 'fixtureacct', 31234, 0, 0, $resources));
        }
    }

    /**
     * Panel-started apps inherit php-cgi's cleaned environment; LANG must be
     * injected via bin-environment (not bin-copy) so libtorrent sees .UTF-8.
     */
    public function testFastcgiBinEnvironmentPinsUtf8LangForPanelStartedApps(): void
    {
        $template = $this->pmssReadRepoFile('etc/seedbox/config/template.lighttpd');
        $this->assertSame(1, preg_match(
            '/"bin-environment"\s*=>\s*\((.*?)\)\s*,\s*"bin-copy-environment"/s',
            $template,
            $envBlock
        ));
        $this->assertStringContainsString('"LANG" => "en_US.UTF-8"', $envBlock[1]);
        $this->assertSame(1, preg_match('/"LANG"\s*=>\s*"([^"]+)"/', $envBlock[1], $lang));
        $this->assertTrue(substr($lang[1], -6) === '.UTF-8', 'LANG must end in .UTF-8 for libtorrent');
        $this->assertSame(1, preg_match(
            '/"bin-copy-environment"\s*=>\s*\((.*?)\)\s*,/s',
            $template,
            $copyBlock
        ));
        $this->assertStringNotContainsString('LANG', $copyBlock[1]);

        foreach (['fixtureacct', 'user-ä', 'qatst'] as $user) {
            $rendered = \pmssLighttpdRenderUserConfig(
                $template,
                $user,
                31234,
                0,
                0,
                ['maxProcs' => 2, 'children' => 6]
            );
            $this->assertSame(1, preg_match(
                '/"bin-environment"\s*=>\s*\((.*?)\)\s*,\s*"bin-copy-environment"/s',
                $rendered,
                $renderedEnv
            ));
            $this->assertStringContainsString('"LANG" => "en_US.UTF-8"', $renderedEnv[1]);
            $this->assertSame(1, substr_count($rendered, '"LANG" => "en_US.UTF-8"'));
        }
    }

    public function testPhpIniContentRendererAppendsMissingDirectives(): void
    {
        $updated = \pmssLighttpdApplyPhpIniContent("engine = On\n", 'fixtureuser', 256);

        $this->assertSame(
            "engine = On\nmemory_limit = 256M\nupload_tmp_dir = /home/fixtureuser/.lighttpd/upload\nerror_log = /home/fixtureuser/.lighttpd/error.log\nsession.upload_progress.enabled = Off\n",
            $updated
        );
        foreach (['', '; error_log = php_errors.log', 'error_log = syslog', 'error_log =', '  ; error_log = /tmp/errors'] as $line) {
            $rendered = \pmssLighttpdApplyPhpIniContent("engine = On\n".$line."\n", 'fixtureuser', 256);
            $this->assertSame(5, substr_count($rendered, "\n"));
            $path = $this->pmssWriteFile($this->pmssMakeTempFile('pmss-http-phpini-'), $rendered);
            $this->assertSame('/home/fixtureuser/.lighttpd/error.log', parse_ini_file($path)['error_log']);
            $this->assertSame($rendered, \pmssLighttpdApplyPhpIniContent($rendered, 'fixtureuser', 256));
        }
    }

    public function testPhpIniContentRendererTurnsSessionUploadProgressOff(): void
    {
        foreach (['session.upload_progress.enabled = On', '  ;session.upload_progress.enabled = On', 'session.upload_progress.enabled=1', ''] as $line) {
            $rendered = \pmssLighttpdApplyPhpIniContent("[Session]\n".$line."\n", 'fixtureuser', 256);
            $this->assertSame(1, substr_count($rendered, 'session.upload_progress.enabled'));
            $path = $this->pmssWriteFile($this->pmssMakeTempFile('pmss-http-phpini-'), $rendered);
            $this->assertSame('', parse_ini_file($path)['session.upload_progress.enabled']);
        }
        $this->pmssAssertRepoFileMatches('etc/skel/.lighttpd/php.ini', '/^session\.upload_progress\.enabled = Off$/m');
    }

    public function testUserConfigApplyFacadeLoadsFocusedHelpers(): void
    {
        $src = $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/lib/lighttpd/userConfigApply.php', [
            "require_once __DIR__.'/configRender.php';",
            "require_once __DIR__.'/delugeWebConf.php';",
            "require_once __DIR__.'/panelSessionLogin.php';",
            "require_once __DIR__.'/proxyFragments.php';",
            "require_once __DIR__.'/resourcePlan.php';",
            "require_once __DIR__.'/userDirectoriesPrepare.php';",
            'function pmssUserConfigLighttpdConfigureUser(',
        ]);
        foreach ([
            'pmssClampLighttpdBandwidthLimits',
            'pmssStripLighttpdWebdavConfig',
            'pmssParseSizeToMiB',
            'pmssComputePhpProcessPlan',
            'pmssShouldConfigureLighttpdForHome',
            'pmssLighttpdWatchdogSocketPaths',
            'pmssEnsureWebdavLockDatabase',
            'pmssDelugeSessionsListDetected',
            'pmssDelugeNormalizeEmptySessionsObject',
            'pmssDelugeReadWebConf',
            'pmssDelugeWriteWebConf',
            'pmssLighttpdManagedProxyFragment',
            'pmssLighttpdPanelSessionConfigApply',
            'pmssLighttpdPanelSessionGateDeploy',
        ] as $functionName) {
            $this->assertTrue(function_exists($functionName), $functionName.' should be loaded through the facade');
        }

        $this->assertSame(
            0,
            preg_match_all('/function\s+pmss[A-Za-z]+LighttpdProxyFragment\(/', $src),
            'Legacy per-service proxy fragment wrappers should stay removed'
        );
    }
}
