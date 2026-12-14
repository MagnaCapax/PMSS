<?php
/** Cover portable shadow replacement and line-keyed web-login preservation. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/lighttpd/htpasswd.php';

final class LighttpdHtpasswdShadowKeepTest extends TestCase
{
    // Synthetic format-shaped fixtures: the writer looks only at the format prefix, never at the digest.
    private const YESCRYPT = '$y$j9T$fixturesalt$fixturehash';
    private const BCRYPT = '$2y$10$fixturesalt.fixturehash';
    private const APR1 = '$apr1$fixture$fixturehash';
    private const SHA512 = '$6$fixturesalt$fixturehash';

    protected function pmssTempDirFixtureArguments(): array { return ['tempDir', 'pmss-htpasswd-shadow-keep-']; }

    private function fixture(string $hash): array
    {
        $user = $this->pmssCurrentOwner();
        $home = $this->pmssEnsureDir($this->tempDir.'/home/'.$user);
        $this->pmssEnsureDir($home.'/.lighttpd');
        $shadow = $this->pmssWriteFile($this->tempDir.'/shadow', $user.':'.$hash.":20000:0:99999:7:::\n");
        return [$user, $shadow, $home.'/.lighttpd/.htpasswd'];
    }

    public function testNonportableShadowKeepsPopulatedAccountLineWithoutWriting(): void
    {
        foreach ([self::YESCRYPT, self::SHA512] as $shadowHash) {
            foreach ([self::BCRYPT, self::APR1] as $webHash) {
                [$user, $shadow, $path] = $this->fixture($shadowHash);
                // Include an empty duplicate first: any populated own line must survive byte-for-byte.
                $original = $user.":\r\nfixtur02:other\r\n".$user.':'.$webHash."\r\n";
                file_put_contents($path, $original);
                chmod($path, 0600);
                clearstatcache(true, $path);
                $before = stat($path);
                $this->assertTrue(\pmssUserHtpasswdSyncFromShadow($user, $shadow, $path, $outcome));
                $this->assertSame('kept', $outcome);
                $this->assertSame($original, file_get_contents($path));
                clearstatcache(true, $path);
                $after = stat($path);
                foreach (['ino', 'mode', 'uid', 'gid', 'size', 'mtime', 'ctime'] as $field) {
                    $this->assertSame($before[$field], $after[$field], $field);
                }
            }
        }
    }

    public function testOnlyPortableBcryptPrefixesReplacePopulatedLine(): void
    {
        foreach (['$2b$', '$2y$'] as $prefix) {
            $hash = $prefix.substr(self::BCRYPT, 4);
            [$user, $shadow, $path] = $this->fixture($hash);
            file_put_contents($path, $user.':'.self::APR1."\n");
            $this->assertTrue(\pmssUserHtpasswdSyncFromShadow($user, $shadow, $path, $outcome));
            $this->assertSame('written', $outcome);
            $this->assertSame($user.':'.$hash."\n", file_get_contents($path));
            clearstatcache(true, $path);
            $this->assertSame(0640, fileperms($path) & 0777);
            $this->assertSame(posix_geteuid(), fileowner($path));
        }
        foreach (['$2a$', '$2x$', '$y$', '$6$', '', ' $2y$'] as $prefix) {
            $this->assertFalse(\pmssUserHtpasswdShadowHashPortable($prefix.'fixture'));
        }
    }

    public function testMissingOrEmptyAccountHashStillTakesShadow(): void
    {
        foreach ([null, '', "fixtur02:other\n", 'prefix', 'empty', 'empty-field'] as $existing) {
            [$user, $shadow, $path] = $this->fixture(self::YESCRYPT);
            if (file_exists($path)) unlink($path);
            if ($existing === 'empty') $existing = $user.":\n";
            if ($existing === 'empty-field') $existing = $user."::extra\n";
            if ($existing === 'prefix') $existing = $user."0:other\n";
            if ($existing !== null) file_put_contents($path, $existing);
            $this->assertTrue(\pmssUserHtpasswdSyncFromShadow($user, $shadow, $path, $outcome));
            $this->assertSame('written', $outcome);
            $this->assertStringContainsString($user.':'.self::YESCRYPT."\n", file_get_contents($path));
            if (strpos((string) $existing, 'other') !== false) {
                $this->assertStringContainsString($existing, file_get_contents($path));
            }
        }
    }

    public function testExplicitPasswordWriterStillReplacesNonportableHashByDefault(): void
    {
        [$user, $shadow, $path] = $this->fixture(self::YESCRYPT);
        file_put_contents($path, $user.':'.self::APR1."\n");
        $this->assertTrue(\pmssUserHtpasswdHashWrite($path, $user, self::YESCRYPT, $user, false, $outcome));
        $this->assertSame('written', $outcome);
        $this->assertSame($user.':'.self::YESCRYPT."\n", file_get_contents($path));
    }

    public function testNonemptyHashFieldIncludesLiteralZero(): void
    {
        [$user, $shadow, $path] = $this->fixture(self::YESCRYPT);
        file_put_contents($path, $user.":0\n");
        $this->assertTrue(\pmssUserHtpasswdSyncFromShadow($user, $shadow, $path, $outcome));
        $this->assertSame('kept', $outcome);
        $this->assertSame($user.":0\n", file_get_contents($path));
    }

    public function testRestoreReportsOnlyWritesWhenAnEntryAppearsBetweenProbes(): void
    {
        [$user, $shadow, $path] = $this->fixture(self::YESCRYPT);
        $original = $user.':'.self::APR1."\n";
        file_put_contents($path, $original);
        $script = <<<'PHP'
namespace HtpasswdRestoreRaceFixture;
// First probe observes absence; the sync then sees the populated regular file.
function lstat($path) { static $first = true; if ($first) { $first = false; return false; } return \lstat($path); }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/lighttpd/htpasswd.php', 'HtpasswdRestoreRaceFixture');
        $script .= 'echo json_encode(["ok" => pmssUserHtpasswdRestoreIfMissing(getenv("PMSS_TEST_USER"), getenv("PMSS_TEST_HOME"), getenv("PMSS_TEST_SHADOW"))]);';
        $result = $this->pmssRunInlinePhpJson($script, ['PMSS_TEST_USER' => $user,
            'PMSS_TEST_HOME' => dirname(dirname($path)), 'PMSS_TEST_SHADOW' => $shadow]);
        $this->assertFalse($result['ok']);
        $this->assertSame($original, file_get_contents($path));
    }

    public function testFailedReadNeverReportsKept(): void
    {
        // Deterministic even as root: inject a failed verified read, not chmod-based unreadability.
        $script = <<<'PHP'
namespace HtpasswdFailedReadFixture;
function pmssUserFilePathIsSafe($path) { return true; }
function lstat($path) { return ['mode' => 0100600]; }
function pmssReadRegularFileContentsVerified($path, $uid, $limit) { return null; }
function pmssUserShadowPasswordHashRead($user, $path) { return '$y$j9T$fixture$hash'; }
function pmssWriteUserFile() { throw new \RuntimeException('unexpected write'); }
function pmssReplaceAccountFile() { throw new \RuntimeException('unexpected write'); }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/lighttpd/htpasswd.php', 'HtpasswdFailedReadFixture');
        $script .= <<<'PHP'
$outcome = 'kept';
$ok = pmssUserHtpasswdSyncFromShadow('fixtur01', '/fixture/shadow', '/fixture/.htpasswd', $outcome);
echo json_encode(['ok' => $ok, 'outcome' => $outcome]);
PHP;
        $this->assertSame(['ok' => false, 'outcome' => null], $this->pmssRunInlinePhpJson($script));
    }
}
