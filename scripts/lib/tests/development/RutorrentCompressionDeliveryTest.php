<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/booleanFixture.php';
require_once __DIR__.'/../../update.php';
require_once __DIR__.'/../../update/users.php';

class RutorrentCompressionDeliveryTest extends FunctionObservationTestCase
{
    private $ctx;
    private $path;
    private const LEGACY = "<?php\n// for php\n\$topDirectory = '/customer/data/';\n";

    protected function setUp(): void
    {
        $account = posix_getpwuid(posix_geteuid());
        $root = $this->pmssMakeTrackedHomeRoot('pmss-compression-delivery-');
        $this->ctx = ['user' => $account['name'], 'home' => $root.'/'.$account['name']];
        $this->path = $this->ctx['home'].'/www/rutorrent/conf/config.php';
        $this->pmssWriteFile($this->path, self::LEGACY);
        chmod($this->path, 0640);
        $this->pmssTrackEnvOverrides(['PMSS_DRY_RUN' => '0', 'PMSS_LOG_DIR' => $root.'/logs']);
    }

    public function testDeliveryPreservesMetadataAccessIniAndRerunDoesNotWrite(): void
    {
        $access = $this->pmssWriteFile(dirname($this->path).'/access.ini', "[custom]\nallow = no\n");
        $before = stat($this->path);
        $accessBefore = stat($access);
        $this->assertTrue(\pmssUserMigrateRutorrentCompression($this->ctx));
        clearstatcache();
        $after = stat($this->path);
        foreach (['uid', 'gid', 'mode'] as $key) $this->assertSame($before[$key], $after[$key]);
        $body = file_get_contents($this->path);
        $this->assertStringContainsString("\$topDirectory = '/customer/data/';", $body);
        $this->assertTrue(\pmssUserMigrateRutorrentCompression($this->ctx));
        clearstatcache();
        $rerun = stat($this->path);
        foreach (['ino', 'uid', 'gid', 'mode', 'size', 'mtime', 'ctime'] as $key) $this->assertSame($after[$key], $rerun[$key]);
        $this->assertSame($body, file_get_contents($this->path));
        $this->assertSame($accessBefore, stat($access));
        $this->assertSame("[custom]\nallow = no\n", file_get_contents($access));
    }

    public function testDryRunLeavesStaleConfigUntouched(): void
    {
        $this->pmssWithEnv(['PMSS_DRY_RUN' => '1'], function (): void {
            $this->assertTrue(\pmssUserMigrateRutorrentCompression($this->ctx));
        });
        $this->assertSame(self::LEGACY, file_get_contents($this->path));
    }

    public function testMissingFileIsNotGenerated(): void
    {
        unlink($this->path);
        $this->assertTrue(\pmssUserMigrateRutorrentCompression($this->ctx));
        $this->assertFalse(file_exists($this->path));
        $this->assertFalse(file_exists(dirname($this->path).'/access.ini'));
    }

    public function testSymlinksHardlinksAndLinkedParentsAreRefused(): void
    {
        $outside = $this->pmssWriteFile($this->pmssMakeTempDir('pmss-compression-outside-').'/config.php', self::LEGACY);
        unlink($this->path);
        foreach (['symlink', 'link'] as $link) {
            $this->assertTrue($link($outside, $this->path));
            $this->assertFalse(\pmssUserMigrateRutorrentCompression($this->ctx));
            $this->assertSame(self::LEGACY, file_get_contents($outside));
            unlink($this->path);
        }
        rmdir(dirname($this->path));
        symlink(dirname($outside), dirname($this->path));
        $this->assertFalse(\pmssUserMigrateRutorrentCompression($this->ctx));
        $this->assertSame(self::LEGACY, file_get_contents($outside));
    }

    public function testInvalidOversizedAndSpecialModeConfigsAreRetained(): void
    {
        foreach (['<?php broken(', '<?php $custom = true;', str_repeat('x', 1048577),
            str_pad(self::LEGACY.'// ', 1048576, 'x')] as $body) {
            file_put_contents($this->path, $body);
            $this->assertFalse(\pmssUserMigrateRutorrentCompression($this->ctx));
            $this->assertSame($body, file_get_contents($this->path));
        }
        file_put_contents($this->path, self::LEGACY);
        chmod($this->path, 04640);
        $this->assertFalse(\pmssUserMigrateRutorrentCompression($this->ctx));
        $this->assertSame(self::LEGACY, file_get_contents($this->path));
    }

    public function testFailedWriteMakesNormalEnvironmentIncompleteAndCanRetry(): void
    {
        $script = $this->pmssObservationFunctionsFixture('CompressionDeliveryFixture',
            ['pmssUpdateUserEnvironment', 'pmssUserMigrateRutorrentCompression'], <<<'PHP'
function pmssBuildUserWebRootContext($user, $sha, &$reason) { return $GLOBALS['ctx']; }
function pmssUserReconcileWebRoot($ctx) { return true; }
function pmssBuildUserContext($user, $sha, &$reason) { return $GLOBALS['ctx']; }
function logmsg($message) {}
function pmssUserEnvironmentHandlers() { return []; }
function pmssTorrentClientsPostSetupConverge($user, $home) {}
function pmssUserMediaStackPanelDeliveryCheck($ctx) { return true; }
function pmssReplaceUserFilePreservingMetadata($path, $body) {
    return $GLOBALS['write'] && \pmssReplaceUserFilePreservingMetadata($path, $body);
}
PHP
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/outputFixture.php'), true).';'
            .'require '.var_export($this->pmssRepoPath('scripts/lib/update.php'), true).';'
            .'require '.var_export($this->pmssRepoPath('scripts/lib/update/users.php'), true).';', []);
        $result = $this->pmssRunInlinePhpJson($script.'$GLOBALS["ctx"] = '.var_export($this->ctx, true).';'.\pmssTestingJsonReportSource(<<<'PHP'
foreach ([false, true] as $write) {
    $GLOBALS['write'] = $write;
    $reason = null;
    [$ok] = \pmssTestingStdoutCapture(__NAMESPACE__.'\\pmssUpdateUserEnvironment', [$GLOBALS['ctx']['user'], '', &$reason]);
    $body = file_get_contents($GLOBALS['ctx']['home'].'/www/rutorrent/conf/config.php');
    $results[] = [$ok, $reason, strpos($body, 'zlib.output_compression') !== false];
}
PHP, '$results', '$results = [];')
        );
        $this->assertSame([[false, 'rutorrent-compression-delivery-failed', false], [true, null, true]], $result);
    }
}
