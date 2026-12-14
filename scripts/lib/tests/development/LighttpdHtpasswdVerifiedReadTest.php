<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/lighttpd/htpasswd.php';

/**
 * The htpasswd hash writer reads the existing file once, as an opened single-link regular
 * file within a size bound. The path-safety pre-check is stubbed open in the fixture, so each
 * case exercises the read's own checks.
 */
final class LighttpdHtpasswdVerifiedReadTest extends TestCase
{
    private const OTHER_TEXT = "fixtur01:existing-hash\n";

    protected function pmssTempDirFixtureArguments(): array { return ['tempDir', 'pmss-htpasswd-verified-']; }

    private function target(): string
    {
        $dir = $this->tempDir.'/home/fixtur01/.lighttpd';
        @mkdir($dir, 0755, true);
        return $dir.'/.htpasswd';
    }

    /** Write fixtur01's entry through the real writer with the path-safety pre-check stubbed open. */
    private function write(string $path, bool $keepExisting = false): bool
    {
        $script = <<<'PHP'
namespace HtpasswdVerifiedReadFixture;
function pmssUserFilePathIsSafe($path) { return true; }
// The by-path pre-checks are stubbed to pass, so the read's own checks decide.
function is_link($path) { return false; }
function is_file($path) { return \file_exists($path); }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/lighttpd/htpasswd.php', 'HtpasswdVerifiedReadFixture');
        $script .= <<<'PHP'
$outcome = 'kept';
$ok = pmssUserHtpasswdHashWrite(getenv('PMSS_TEST_PATH'), 'fixtur01', '$6$new$hash', getenv('PMSS_TEST_OWNER'), getenv('PMSS_TEST_KEEP') === '1', $outcome);
echo json_encode(['ok' => $ok, 'outcome' => $outcome]);
PHP;
        $result = $this->pmssRunInlinePhpJson($script, ['PMSS_TEST_PATH' => $path,
            'PMSS_TEST_OWNER' => $this->pmssCurrentOwner(), 'PMSS_TEST_KEEP' => $keepExisting ? '1' : '0']);
        if ($result['ok'] === false) $this->assertSame(null, $result['outcome']);
        return $result['ok'] === true;
    }

    public function testRegularFileKeepsOtherEntriesAndCrlfLines(): void
    {
        $path = $this->target();
        file_put_contents($path, "fixtur02:keep-me\r\nfixtur01:old\r\nfixtur03:keep-too");

        $this->assertTrue($this->write($path));
        $this->assertSame("fixtur02:keep-me\nfixtur01:\$6\$new\$hash\nfixtur03:keep-too\n", (string) file_get_contents($path));
    }

    public function testEmptyFileGainsOnlyTheEntry(): void
    {
        $path = $this->target();
        file_put_contents($path, '');

        $this->assertTrue($this->write($path));
        $this->assertSame("fixtur01:\$6\$new\$hash\n", (string) file_get_contents($path));
    }

    public function testLinkAtThePathIsNotReadOrReplaced(): void
    {
        $path = $this->target();
        $other = $this->tempDir.'/other-target';
        file_put_contents($other, self::OTHER_TEXT);
        $this->pmssCreateSymlinkOrSkip($other, $path);

        $this->assertFalse($this->write($path));
        $this->assertFalse($this->write($path, true));
        $this->assertSame(self::OTHER_TEXT, file_get_contents($other));
        $this->assertTrue(is_link($path));
    }

    public function testFifoAtThePathDoesNotBlock(): void
    {
        $path = $this->target();
        if (!function_exists('posix_mkfifo') || !@posix_mkfifo($path, 0600)) {
            throw new SkipTest('cannot create a FIFO here');
        }

        $this->assertFalse($this->write($path));
        $this->assertFalse($this->write($path, true));
        $this->assertSame(0010000, fileperms($path) & 0170000, 'the FIFO must be left in place');
    }

    public function testSecondNameForTheFileIsRefused(): void
    {
        $path = $this->target();
        $other = $this->tempDir.'/other-name';
        file_put_contents($other, self::OTHER_TEXT);
        if (!@link($other, $path)) {
            throw new SkipTest('cannot create a hard link here');
        }

        $this->assertFalse($this->write($path));
        $this->assertFalse($this->write($path, true));
        $this->assertSame(self::OTHER_TEXT, file_get_contents($other));
    }

    public function testOversizeFileIsRefusedUnread(): void
    {
        $path = $this->target();
        $big = "fixtur01:".str_repeat('a', PMSS_USER_HTPASSWD_MAX_BYTES)."\n";
        file_put_contents($path, $big);

        $this->assertFalse($this->write($path));
        $this->assertFalse($this->write($path, true));
        $this->assertSame(strlen($big), filesize($path));
    }

    public function testWriterReadsOnlyThroughTheVerifiedReader(): void
    {
        $this->pmssAssertRepoFileContract('scripts/lib/lighttpd/htpasswd.php', [
            'required' => ['pmssReadRegularFileContentsVerified($htpasswdPath, null, PMSS_USER_HTPASSWD_MAX_BYTES)'],
            'forbidden' => ['@file($htpasswdPath' => 'the htpasswd file must not be read by path'],
        ]);
    }
}
