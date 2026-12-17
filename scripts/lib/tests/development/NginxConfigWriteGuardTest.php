<?php
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/nginxConfig/userConfigsGenerate.php';
require_once dirname(__DIR__, 2).'/nginxUserHosts.php';
require_once dirname(__DIR__, 2).'/user/identity.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';

/**
 * Verify nginx config generation uses guarded file writes.
 */
class NginxConfigWriteGuardTest extends InputObservationTestCase
{
    protected function pmssTempDirFixtureArguments(): array { return ['tempDir', 'pmss-nginx-config-write-']; }

    public function testWriteFileStoresContentWithManagedPermissions(): void
    {
        $path = $this->tempDir.'/conf.d/pmss-user-fixtur01.conf';
        $this->pmssEnsureDir(dirname($path));

        $this->assertTrue(\pmssCreateNginxConfigWriteFile($path, "server {}\n", 'fixtur01', 'public subdomain config'));
        $this->assertEquals("server {}\n", (string) file_get_contents($path));
        $this->assertEquals(0640, fileperms($path) & 0777);
    }

    public function testWriteFileReplacesExistingRegularFile(): void
    {
        $path = $this->tempDir.'/users/fixtur01';
        $this->pmssWriteFile($path, "old\n");

        $this->assertTrue(\pmssCreateNginxConfigWriteFile($path, "new\n", 'fixtur01', 'user config'));
        $this->assertEquals("new\n", (string) file_get_contents($path));
    }

    public function testWriteFileRejectsSymlinkTarget(): void
    {
        [$realPath, $linkPath] = $this->pmssCreateSymlinkedFileOrSkip($this->tempDir.'/real.conf', $this->tempDir.'/link.conf', "keep\n");

        $this->assertFalse(\pmssCreateNginxConfigWriteFile($linkPath, "replace\n", 'fixtur01', 'user config'));
        $this->assertEquals("keep\n", (string) file_get_contents($realPath));
    }

    public function testWriteFileRejectsMissingParentDirectory(): void
    {
        $path = $this->tempDir.'/missing/pmss-user-fixtur01.conf';

        $this->assertFalse(\pmssCreateNginxConfigWriteFile($path, "server {}\n", 'fixtur01', 'public subdomain config'));
        $this->assertFalse(file_exists($path));
    }

    public function testRemoveFileDeletesRegularFile(): void
    {
        $path = $this->pmssWriteFile($this->tempDir.'/users/fixtur01', "old\n");

        $this->assertTrue(\pmssCreateNginxConfigRemoveFile($path, 'fixtur01', 'stale user config'));
        $this->assertFalse(file_exists($path));
    }

    public function testRemoveFileTreatsMissingFileAsConverged(): void
    {
        $path = $this->tempDir.'/users/missing';
        $this->pmssEnsureDir(dirname($path));

        $this->assertTrue(\pmssCreateNginxConfigRemoveFile($path, 'fixtur01', 'stale user config'));
        $this->assertFalse(file_exists($path));
    }

    public function testRemoveFileRejectsSymlinkTarget(): void
    {
        [$realPath, $linkPath] = $this->pmssCreateSymlinkedFileOrSkip($this->tempDir.'/real.conf', $this->tempDir.'/link.conf', "keep\n");

        $this->assertFalse(\pmssCreateNginxConfigRemoveFile($linkPath, 'fixtur01', 'stale user config'));
        $this->assertEquals("keep\n", (string) file_get_contents($realPath));
        $this->assertTrue(is_link($linkPath), 'symlink target must remain untouched');
    }

    public function testRemoveFileRejectsDirectoryTarget(): void
    {
        $path = $this->pmssEnsureDir($this->tempDir.'/users/fixtur01');

        $this->assertFalse(\pmssCreateNginxConfigRemoveFile($path, 'fixtur01', 'stale user config'));
        $this->assertTrue(is_dir($path), 'directory target must remain untouched');
    }

    public function testReconcileRemovesOnlyObsoleteUserVariants(): void
    {
        $ctx = ['nginxUsersDir' => $this->tempDir.'/users', 'subdomainConfigDir' => $this->tempDir.'/conf.d', 'subdomainEnabled' => true];
        $paths = \pmssCreateNginxConfigManagedUserPaths('fixtur01', $ctx);
        foreach ($paths as $path) $this->pmssWriteFile($path, "old\n");

        $this->assertTrue(\pmssCreateNginxConfigReconcileStaleUserFiles('fixtur01', $ctx, [$paths['user'], $paths['public']]));
        $this->assertTrue(is_file($paths['user']));
        $this->assertTrue(is_file($paths['public']));
        $this->assertFalse(file_exists($paths['private']));
    }

    public function testOrphanPruneUsesSelectedUserSet(): void
    {
        $ctx = ['nginxUsersDir' => $this->tempDir.'/users', 'subdomainConfigDir' => $this->tempDir.'/conf.d', 'subdomainEnabled' => true];
        foreach (['fixtur01', 'fixtur02'] as $user) {
            foreach (\pmssCreateNginxConfigManagedUserPaths($user, $ctx) as $path) $this->pmssWriteFile($path, "managed\n");
        }

        $this->assertTrue(\pmssCreateNginxConfigPruneOrphans(['fixtur01'], $ctx));
        foreach (\pmssCreateNginxConfigManagedUserPaths('fixtur01', $ctx) as $label => $path) {
            $this->assertSame($label !== 'private', is_file($path));
        }
        foreach (\pmssCreateNginxConfigManagedUserPaths('fixtur02', $ctx) as $path) $this->assertFalse(file_exists($path));
    }

    public function testOrphanPruneRemovesARemovedAccountsPublishedBillingIdentity(): void
    {
        $ctx = ['nginxUsersDir' => $this->tempDir.'/users', 'subdomainConfigDir' => $this->tempDir.'/conf.d', 'subdomainEnabled' => true,
            'billingPublicDir' => $this->tempDir.'/billing'];
        $current = $this->pmssWriteFile($ctx['billingPublicDir'].'/fixtur01', "123\n");
        $removed = $this->pmssWriteFile($ctx['billingPublicDir'].'/fixtur02', "456\n");
        $kept = [$this->pmssWriteFile($ctx['billingPublicDir'].'/README', "keep\n"), $this->pmssWriteFile($ctx['billingPublicDir'].'/FIXTUR01', "keep\n")];

        $this->assertTrue(\pmssCreateNginxConfigPruneOrphans(['fixtur01'], $ctx));
        $this->assertSame("123\n", file_get_contents($current));
        $this->assertFalse(file_exists($removed));
        foreach ($kept as $path) $this->assertSame("keep\n", file_get_contents($path));

        unset($ctx['billingPublicDir']);
        $this->assertTrue(\pmssCreateNginxConfigPruneOrphans([], $ctx));
        $this->assertSame("123\n", file_get_contents($current));
    }

    public function testOrphanPruneKeepsFilesOutsideGeneratedNameShapes(): void
    {
        $ctx = ['nginxUsersDir' => $this->tempDir.'/users', 'subdomainConfigDir' => $this->tempDir.'/conf.d', 'subdomainEnabled' => true];
        $kept = [
            $this->pmssWriteFile($ctx['nginxUsersDir'].'/README', "keep\n"),
            $this->pmssWriteFile($ctx['nginxUsersDir'].'/fixtur01.backup', "keep\n"),
            $this->pmssWriteFile($ctx['subdomainConfigDir'].'/pmss-user-FIXTUR01.conf', "keep\n"),
            $this->pmssWriteFile($ctx['subdomainConfigDir'].'/pmss-user-fixtur01-extra.conf', "keep\n"),
        ];
        $orphan = $this->pmssWriteFile($ctx['subdomainConfigDir'].'/pmss-user-fixtur02.conf', "remove\n");

        $this->assertTrue(\pmssCreateNginxConfigPruneOrphans([], $ctx));
        foreach ($kept as $path) $this->assertSame("keep\n", file_get_contents($path));
        $this->assertFalse(file_exists($orphan));
    }

    public function testOrphanPruneReportsFailedGlobScan(): void
    {
        $script = <<<'PHP'
namespace NginxPruneGlobFixture;
function glob($pattern) { return false; }
function pmssValidateUsername($user) { return preg_match('/^[a-z][a-z0-9]{0,7}$/D', $user) === 1; }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/nginxConfig/userConfigsReconcile.php', 'NginxPruneGlobFixture');
        $script .= 'echo json_encode(["ok" => pmssCreateNginxConfigPruneOrphans([], ["subdomainEnabled" => true])]);';

        $this->assertSame(['ok' => false], $this->pmssRunInlinePhpJson($script));
    }

    public function testRetiredHashConfigPruneUsesExactGeneratedFilename(): void
    {
        $ctx = ['nginxUsersDir' => $this->tempDir.'/users', 'subdomainConfigDir' => $this->tempDir.'/conf.d', 'subdomainEnabled' => false];
        $generated = $this->pmssWriteFile($ctx['subdomainConfigDir'].'/pmss-user-fixtur01-hash.conf', "old\n");
        $lookalike = $this->pmssWriteFile($ctx['subdomainConfigDir'].'/pmss-user-FIXTUR01-hash.conf', "keep\n");
        $backup = $this->pmssWriteFile($ctx['subdomainConfigDir'].'/pmss-user-fixtur01-hash.conf.bak', "keep\n");

        $this->assertTrue(\pmssCreateNginxConfigPruneOrphans(['fixtur01'], $ctx));
        $this->assertFalse(file_exists($generated));
        $this->assertTrue(is_file($lookalike));
        $this->assertTrue(is_file($backup));
    }

    public function testGeneratorWriteFailurePreservesPriorTarget(): void
    {
        $homeBase = $this->tempDir.'/home';
        $runtimePortDir = $this->tempDir.'/ports';
        $nginxUsersDir = $this->tempDir.'/users';
        $this->pmssWriteFiles($homeBase.'/fixtur01', ['.rtorrent.rc' => "schedule = test\n", '.lighttpd.conf' => "server.port = 12345\n"]);
        $this->pmssWriteFile($runtimePortDir.'/lighttpd-fixtur01', "12345\n");
        $priorRoute = $this->pmssWriteFile($this->tempDir.'/prior-route', "old route\n");
        $this->pmssEnsureDir($nginxUsersDir);
        $this->pmssCreateSymlinkOrSkip($priorRoute, $nginxUsersDir.'/fixtur01');
        $ctx = ['nginxUsersDir' => $nginxUsersDir, 'homeBase' => $homeBase, 'runtimePortDir' => $runtimePortDir,
            'userTemplate' => 'proxy ##username ##serverPort', 'subdomainEnabled' => false];

        $this->assertSame(PMSS_NGINX_USER_CONFIG_WRITE_FAILED, \pmssCreateNginxConfigGenerateUser('fixtur01', $ctx, false));
        $this->assertEquals("old route\n", (string) file_get_contents($priorRoute));
        $this->assertTrue(is_link($nginxUsersDir.'/fixtur01'));
    }

    public function testActiveAndSuspendedGenerationKeepsRenderedRoutesAndCleanup(): void
    {
        $home = $this->tempDir.'/home/fixtur01';
        $users = $this->tempDir.'/users';
        $conf = $this->tempDir.'/conf.d';
        $ports = $this->tempDir.'/ports';
        $this->pmssWriteFiles($home, ['.rtorrent.rc' => "schedule = test\n", '.lighttpd.conf' => "server.port = 12345\n"]);
        $this->pmssWriteFile($ports.'/lighttpd-fixtur01', "12345\n");
        $this->pmssEnsureDir($users);
        $ctx = [
            'homeBase' => $this->tempDir.'/home', 'runtimePortDir' => $ports,
            'nginxUsersDir' => $users, 'subdomainConfigDir' => $conf,
            'subdomainEnabled' => true, 'subdomainBase' => 'example.test',
            'userTemplate' => 'active ##username ##serverPort',
            'suspendedTemplate' => 'suspended ##username',
            'publicSubdomainTemplate' => 'public ##host## ##port##',
            'publicSuspendedTemplate' => 'suspended public ##host##',
        ];
        $public = $conf.'/pmss-user-fixtur01.conf';
        $private = $conf.'/pmss-user-fixtur01-hash.conf';
        $this->pmssWriteFile($private, "stale\n");

        $this->assertSame(PMSS_NGINX_USER_CONFIG_GENERATED, \pmssCreateNginxConfigGenerateUser('fixtur01', $ctx, false));
        $this->assertSame('active fixtur01 12345', file_get_contents($users.'/fixtur01'));
        $this->assertSame('public fixtur01.example.test 12345', file_get_contents($public));
        $this->assertFalse(file_exists($private));

        $ctx['userTemplate'] = false;
        $this->assertSame(PMSS_NGINX_USER_CONFIG_SKIPPED, \pmssCreateNginxConfigGenerateUser('fixtur01', $ctx, false));
        $this->assertFalse(file_exists($users.'/fixtur01'));
        $this->assertSame('public fixtur01.example.test 12345', file_get_contents($public));

        $this->pmssEnsureDir($home.'/www-disabled');
        $this->assertSame(PMSS_NGINX_USER_CONFIG_GENERATED, \pmssCreateNginxConfigGenerateUser('fixtur01', $ctx, false));
        $this->assertSame('suspended fixtur01', file_get_contents($users.'/fixtur01'));
        $this->assertSame('suspended public fixtur01.example.test', file_get_contents($public));
        $this->assertFalse(file_exists($private));

        $ctx['suspendedTemplate'] = false;
        $this->assertSame(PMSS_NGINX_USER_CONFIG_SKIPPED, \pmssCreateNginxConfigGenerateUser('fixtur01', $ctx, false));
        $this->assertFalse(file_exists($users.'/fixtur01'));
        $this->assertFalse(file_exists($public));
    }

    public function testPrimaryTemplateRenderingPreservesRepeatedAndUnknownTokens(): void
    {
        $home = $this->tempDir.'/home/fixtur01';
        $this->pmssWriteFiles($home, ['.rtorrent.rc' => "schedule = test\n", '.lighttpd.conf' => "server.port = 12345\n"]);
        $this->pmssWriteFile($this->tempDir.'/ports/lighttpd-fixtur01', "12345\n");
        $this->pmssEnsureDir($this->tempDir.'/users');
        $ctx = [
            'homeBase' => $this->tempDir.'/home', 'runtimePortDir' => $this->tempDir.'/ports',
            'nginxUsersDir' => $this->tempDir.'/users', 'subdomainEnabled' => false,
            'userTemplate' => '##username|##username|##serverPort|##unknown',
            'suspendedTemplate' => '##username|##serverPort|##unknown',
        ];

        $this->assertSame(PMSS_NGINX_USER_CONFIG_GENERATED, \pmssCreateNginxConfigGenerateUser('fixtur01', $ctx, false));
        $this->assertSame('fixtur01|fixtur01|12345|##unknown', file_get_contents($this->tempDir.'/users/fixtur01'));

        $ctx['userTemplate'] = '##delugeWebPort|##delugeWebPort|##serverPort';
        $this->assertSame(PMSS_NGINX_USER_CONFIG_GENERATED, \pmssCreateNginxConfigGenerateUser('fixtur01', $ctx, false));
        $this->assertSame('1|1|12345', file_get_contents($this->tempDir.'/users/fixtur01'));

        $this->pmssEnsureDir($home.'/www-disabled');
        $this->assertSame(PMSS_NGINX_USER_CONFIG_GENERATED, \pmssCreateNginxConfigGenerateUser('fixtur01', $ctx, false));
        $this->assertSame('fixtur01|##serverPort|##unknown', file_get_contents($this->tempDir.'/users/fixtur01'));
    }

    public function testIntentionalSkipKeepsSingleUserRouteButFullRunRemovesIt(): void
    {
        $ctx = ['nginxUsersDir' => $this->tempDir.'/users', 'homeBase' => $this->tempDir.'/home',
            'runtimePortDir' => $this->tempDir.'/ports', 'subdomainEnabled' => false];
        $this->pmssEnsureDir($ctx['homeBase'].'/fixtur01');
        $route = $this->pmssWriteFile($ctx['nginxUsersDir'].'/fixtur01', "old route\n");

        $this->assertSame(PMSS_NGINX_USER_CONFIG_SKIPPED, \pmssCreateNginxConfigGenerateUser('fixtur01', $ctx, true));
        $this->assertTrue(is_file($route));
        $this->assertSame(PMSS_NGINX_USER_CONFIG_SKIPPED, \pmssCreateNginxConfigGenerateUser('fixtur01', $ctx, false));
        $this->assertFalse(file_exists($route));
    }

    public function testServiceableRouteRequiresSafeRegularFile(): void
    {
        $ctx = ['nginxUsersDir' => $this->tempDir.'/users', 'subdomainEnabled' => false];
        $route = $this->pmssWriteFile($ctx['nginxUsersDir'].'/fixtur01', "route\n");
        $this->assertTrue(\pmssCreateNginxConfigUserRouteIsServiceable('fixtur01', $ctx));
        @unlink($route);
        $target = $this->pmssWriteFile($this->tempDir.'/target', "route\n");
        $this->pmssCreateSymlinkOrSkip($target, $route);
        $this->assertFalse(\pmssCreateNginxConfigUserRouteIsServiceable('fixtur01', $ctx));
        @unlink($route);
        $this->assertFalse(\pmssCreateNginxConfigUserRouteIsServiceable('fixtur01', $ctx));
    }

    /** Run the real setup with every host read, change and command intercepted, and a user route on the host that glob() lists for any pattern. */
    private function runSetupWithRoutesOnHost(): array
    {
        $script = $this->pmssObservationLibraryFixture('NginxSetupRoutesFixture', 'scripts/lib/nginxConfig/setup.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/nginxUserHosts.php'), true).';'.<<<'FIXTURE'
$GLOBALS['events'] = [];
function record(array $event) { observe($event, null, $event[0]); }
function glob($pattern) { record(['glob', $pattern]); return ['/etc/nginx/users/fixtur01', '/etc/nginx/conf.d/pmss-user-fixtur01.conf']; }
function file_get_contents($path) { record(['read', $path]); return "listen 80;\n||SSL_SETTINGS_CONFIGURED_HERE||"; }
function file_exists($path) {
    if (in_array($path, ['/etc/nginx/ssl/nginx.crt', '/etc/nginx/sites-enabled/default'], true)) return true;
    return strpos($path, '/etc/letsencrypt/') === 0 ? false : (bool) record(['probe', $path]);
}
function is_dir($path) { return false; }
function is_file($path) { return strpos($path, '/etc/nginx/conf.d/') === 0; }
function is_link($path) { return false; }
function is_readable($path) { return true; }
function fwrite($stream, $bytes) { return strlen($bytes); }
function pmssDirEnsureExists($path, $mode) { record(['directory', $path]); return true; }
function pmssEnsureSafeDir($path, $mode) { record(['mode', $path]); return true; }
function pmssBackupCriticalConfig($service, $path) { record(['backup', $path]); }
function copy($source, $target) { record(['copy', $target]); return true; }
function pmssFileWriteComplete($path, $content) { record(['write', $path]); return true; }
function symlink($target, $path) { record(['link', $path]); return true; }
function unlink($path) { record(['remove', $path]); return true; }
function rmdir($path) { record(['remove', $path]); return true; }
function passthru($command) { record(['command', $command]); }
function pmssPathTargetIsSafe($path, $a, $b) { return true; }
function pmssHostnameRead() { return 'node.example.test'; }
function pmssWriteManagedFile($path, $content, $owner, $group, $mode) { record(['managed', $path]); return true; }
function pmssNginxUserSubdomainTemplates() { return ['public' => 'public', 'publicSuspended' => 'suspended', 'publicMoved' => 'moved']; }
FIXTURE
            , ['observe'], ['setupFilesystem.php', 'setupTls.php', 'setupDefaultSite.php', 'setupAccountUi.php']);
        return $this->pmssRunInlinePhpJson($script.'\\pmssTestingOperationSnapshot(__NAMESPACE__."\\\\pmssCreateNginxConfigSetup"); echo json_encode($GLOBALS["events"]);');
    }

    public function testSetupDoesNotDeleteRoutesBeforeGeneration(): void
    {
        $events = $this->runSetupWithRoutesOnHost();
        $this->assertTrue(count($events) > 20, 'the whole setup ran: '.count($events).' events');
        // Setup removes only the retired default pages; the routes of the accounts stay until generation has run.
        $removed = array_values(array_map(static function (array $event): string { return $event[1]; }, array_filter($events, static function (array $event): bool { return $event[0] === 'remove'; })));
        $this->assertSame(['/etc/nginx/conf.d/pmss-pikkumies-default.conf', '/etc/nginx/conf.d/pmss-pikkumies-hermes-default.conf', '/etc/nginx/conf.d/pmss-hermes-default.conf'], $removed);
        foreach ($events as $event) $this->assertFalse(strpos((string) ($event[1] ?? ''), 'fixtur01') !== false, json_encode($event));
        // The generator prunes orphans only after it has written the routes of the accounts it knows.
        $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/nginxConfig/main.php', [
            'pmssCreateNginxConfigPruneOrphans($users, $ctx)',
            'PMSS_NGINX_USER_CONFIG_WRITE_FAILED',
            'pmssCreateNginxConfigUserRouteIsServiceable($thisUser, $ctx)',
        ]);
    }
    public function testExtractedGenerationHelpersKeepSubdomainAndLegacyDelugeContracts(): void
    {
        $configDir = $this->pmssEnsureDir($this->tempDir.'/conf.d');
        $ctx = ['subdomainConfigDir' => $configDir, 'nginxSslBlock' => 'ssl-on', 'publicSubdomainTemplate' => 'public ##host## ##user## ##port## ##ssl_block##'];
        $this->assertTrue(\pmssCreateNginxConfigWriteSubdomainConfigs($ctx, 'fixtur01', 'example.test', false, 12345));
        $this->assertEquals('public fixtur01.example.test fixtur01 12345 ssl-on', (string) file_get_contents($configDir.'/pmss-user-fixtur01.conf'));
        $this->assertFalse(file_exists($configDir.'/pmss-user-fixtur01-hash.conf'));

        $homeDir = $this->pmssEnsureDir($this->tempDir.'/home/fixtur01');
        $target = $this->pmssWriteFile($this->tempDir.'/outside-port', "62000\n");
        $this->pmssCreateSymlinkOrSkip($target, $homeDir.'/.delugeWebPort');
        $this->pmssWriteFile($homeDir.'/.delugePort', "65535\n");
        $this->assertEquals(1, \pmssCreateNginxConfigLegacyDelugeWebPort($homeDir, 'fixtur01'));
    }

    public function testLegacyDelugePortReaderRequiresOpenedRegularEntry(): void
    {
        $homeDir = $this->tempDir.'/home/fixtur01';
        $port = $this->pmssWriteFile($homeDir.'/.delugeWebPort', "23000\n");
        $owner = (int) fileowner($port);
        $this->assertSame("23000\n", \pmssReadRegularFileContentsVerified($port, $owner, 32));
        $this->assertSame(null, \pmssReadRegularFileContentsVerified($port, $owner + 1, 32));
        $this->assertSame(null, \pmssReadRegularFileContentsVerified($port, $owner, 3));
        $second = $homeDir.'/.delugePort';
        $this->assertTrue(link($port, $second));
        $this->assertSame(null, \pmssReadRegularFileContentsVerified($port, $owner, 32));
        $this->assertSame(1, \pmssCreateNginxConfigLegacyDelugeWebPort($homeDir, 'fixtur01'));
    }

    /** A link planted where the generator writes (the public vhost, the user route) is never written through: the file it points to keeps its content. */
    public function testGeneratorUsesGuardedWriterForNginxOutputs(): void
    {
        foreach (['conf.d/pmss-user-fixtur01.conf', 'users/fixtur01'] as $output) {
            $base = $this->pmssMakeTempDir('pmss-nginx-link-');
            $this->pmssWriteFiles($base.'/home/fixtur01', ['.rtorrent.rc' => "schedule = test\n", '.lighttpd.conf' => "server.port = 12345\n"]);
            $this->pmssWriteFile($base.'/ports/lighttpd-fixtur01', "12345\n");
            $outside = $this->pmssWriteFile($base.'/outside', "keep\n");
            $this->pmssEnsureDir($base.'/users');
            $this->pmssEnsureDir($base.'/conf.d');
            $this->pmssCreateSymlinkOrSkip($outside, $base.'/'.$output);
            $ctx = ['homeBase' => $base.'/home', 'runtimePortDir' => $base.'/ports', 'nginxUsersDir' => $base.'/users', 'subdomainConfigDir' => $base.'/conf.d',
                'subdomainEnabled' => true, 'subdomainBase' => 'example.test', 'userTemplate' => 'active ##username ##serverPort',
                'publicSubdomainTemplate' => 'public ##host## ##port##'];

            $this->assertSame(PMSS_NGINX_USER_CONFIG_WRITE_FAILED, \pmssCreateNginxConfigGenerateUser('fixtur01', $ctx, false), $output);
            $this->assertSame("keep\n", file_get_contents($outside), $output);
            $this->assertTrue(is_link($base.'/'.$output), $output);
        }
    }
}
