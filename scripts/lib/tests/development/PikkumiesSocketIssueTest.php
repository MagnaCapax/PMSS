<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/pikkumiesSocket.php';
require_once dirname(__DIR__, 4).'/etc/skel/bin/pikkumiesHermesRuntime.php';

/** Run issuance against private files, intercepting only the cookie response boundary. */
final class PikkumiesSocketIssueTest extends TestCase
{
    private function home(): string
    {
        $home = $this->pmssMakeTempDir('pmss-socket-issue-', 0700);
        $this->pmssEnsureDir($home.'/.lighttpd', 0700);
        return $home;
    }

    public function testEachOpenHasAFreshPrivateIdRecordAndOnlyTheNewestEightSurvive(): void
    {
        $home = $this->home();
        $ids = [];
        for ($i = 0; $i < 10; ++$i) {
            $ids[] = \pmssPikkumiesSocketMint($home, 1000000 + $i);
            $this->assertMatches('/^[0-9a-f]{64}$/D', $ids[$i]);
        }
        $this->assertSame(10, count(array_unique($ids)));
        $expected = '';
        for ($i = 9; $i >= 2; --$i) $expected .= $ids[$i].'='.(1000000 + $i)."\n";
        $path = $home.'/.lighttpd/pikkumies-socket';
        $this->assertSame($expected, file_get_contents($path));
        $this->assertSame(0600, fileperms($path) & 0777);
        $this->assertSame(posix_geteuid(), fileowner($path));
        foreach (array_slice($ids, 0, 2) as $id) $this->assertStringNotContainsString($id, $expected);
    }

    public function testExpiredFutureAndMalformedRecordsArePrunedWhileLiveOpensRemain(): void
    {
        $home = $this->home();
        $path = $home.'/.lighttpd/pikkumies-socket';
        $old = \pmssPikkumiesSocketMint($home, 1000000 - 28800);
        $live = \pmssPikkumiesSocketMint($home, 1000000 - 28799);
        file_put_contents($path, $old.'='.(1000000 - 28800)."\n"
            .$live.'='.(1000000 - 28799)."\n".str_repeat('f', 64)."=1000001\ninvalid\n", LOCK_EX);
        $fresh = \pmssPikkumiesSocketMint($home, 1000000);
        $this->assertMatches('/^[0-9a-f]{64}$/D', $fresh);
        $this->assertSame($fresh."=1000000\n".$live.'='.(1000000 - 28799)."\n", file_get_contents($path));
    }

    private function issue(string $home, bool $writeFails = false, string $user = 'fixtur01'): array
    {
        $script = 'namespace SocketIssueFixture; $GLOBALS["cookies"] = [];'
            .'function time() { return 1000000; }'
            .'function setcookie($name, $value, $options) { $GLOBALS["cookies"][] = [$name, $value, $options]; return true; }'
            .'function fwrite($file, $content) { return '.($writeFails ? 'false' : '\\fwrite($file, $content)').'; }'
            .'const PMSS_PIKKUMIES_SOCKET_LIFETIME = 28800;'
            .\pmssTestingFunctionExports(['pmssPikkumiesSocketMint', 'pmssPikkumiesSocketIssue'], 'SocketIssueFixture', ['Throwable' => '\\Throwable'])
            .'$ok = pmssPikkumiesSocketIssue('.var_export($home, true).', '.var_export($user, true).');'
            .'echo json_encode([$ok, $GLOBALS["cookies"], "page continued"]);';
        return $this->pmssRunInlinePhpJson($script);
    }

    public function testCookieAttributesMatchTheExactSocketAndNeverCarryAPassword(): void
    {
        $home = $this->home();
        [$ok, $cookies, $page] = $this->issue($home);
        $this->assertTrue($ok);
        $this->assertSame('page continued', $page);
        $this->assertSame(1, count($cookies));
        [$name, $id, $options] = $cookies[0];
        $this->assertSame('pmss_pikkumies_socket', $name);
        $this->assertMatches('/^[0-9a-f]{64}$/D', $id);
        $this->assertSame(['expires' => 1028800, 'path' => '/user-fixtur01/pikkumies/ws',
            'secure' => true, 'httponly' => true, 'samesite' => 'Lax'], $options);
        $this->assertSame($id."=1000000\n", file_get_contents($home.'/.lighttpd/pikkumies-socket'));
    }

    public function testWriteFailureUnsafePathsAndInvalidAccountDoNotIssueACookieOrBreakThePage(): void
    {
        $home = $this->home();
        $this->assertSame([false, [], 'page continued'], $this->issue($home, true));
        $this->assertSame([false, [], 'page continued'], $this->issue($home.'/missing'));
        $this->assertSame([false, [], 'page continued'], $this->issue($home, false, '../bad'));
        $path = $home.'/.lighttpd/pikkumies-socket';
        chmod($path, 0644);
        clearstatcache(true, $path);
        $this->assertSame([false, [], 'page continued'], $this->issue($home));
        unlink($path);
        symlink($home.'/untouched', $path);
        $this->assertSame([false, [], 'page continued'], $this->issue($home));
        $this->assertFalse(file_exists($home.'/untouched'));
    }

    public function testStoppingTheSimplifiedUiRevokesEvenWithoutARunningProcess(): void
    {
        $home = $this->home();
        $this->assertTrue(\pmssPikkumiesSocketMint($home) !== '');
        \pmssPikkumiesSimplifiedStop(\pmssPikkumiesHermesPaths($home));
        $this->assertFalse(file_exists($home.'/.lighttpd/pikkumies-socket'));
        // Repeating stop stays harmless and does not recreate a credential.
        \pmssPikkumiesSimplifiedStop(\pmssPikkumiesHermesPaths($home));
        $this->assertFalse(file_exists($home.'/.lighttpd/pikkumies-socket'));
    }
}
