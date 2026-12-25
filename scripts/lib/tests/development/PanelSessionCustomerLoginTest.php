<?php
namespace PMSS\Tests;

require_once dirname(__DIR__, 4).'/etc/skel/www/panelSession.php';
require_once __DIR__.'/PanelSessionLockFixture.php';

class PanelSessionCustomerLoginTest extends TestCase
{
    use PanelSessionLockFixture;

    private function fixturePaths(string $username = 'fixtur01'): array
    {
        $home = $this->pmssEnsureDir($this->pmssMakeTempDir('pmss-panel-session-home-').'/'.$username);
        $this->pmssEnsureDir($home.'/.lighttpd');
        return \pmssPanelSessionPaths($home);
    }

    private function writeHtpasswd(array $paths, string $username = 'fixtur01', string $password = 'secret'): string
    {
        $hash = crypt($password, '$6$rounds=5000$pmsspaneltest$');
        $this->assertTrue(is_string($hash) && $hash !== '');
        $this->pmssWriteFile($paths['htpasswd'], $username.':'.$hash."\n");
        return $hash;
    }

    public function testHtpasswdCryptCompareAcceptsExpectedPasswordOnly(): void
    {
        $paths = $this->fixturePaths();
        $hash = $this->writeHtpasswd($paths);

        $this->assertTrue(\pmssPanelSessionPasswordMatchesHash('secret', $hash));
        $this->assertFalse(\pmssPanelSessionPasswordMatchesHash('wrong', $hash));
        $this->assertTrue(\pmssPanelSessionPasswordValid($paths, 'fixtur01', 'secret'));
        $this->assertFalse(\pmssPanelSessionPasswordValid($paths, 'fixtur02', 'secret'));
    }

    public function testHtpasswdApr1MatchesIndependentOpenSslVectors(): void
    {
        // OpenSSL 3.5.7 passwd, apr1 mode, fixed salts, passwords supplied on stdin.
        $vectors = [
            ['secret', '$apr1$abcdefgh$h9FWgUz3n9YxylKLlR5SQ/'],
            ['päss \'$"; `echo fixture` \\ end', '$apr1$abcdefgh$zNhXk28cvJIaE69oK8Unf/'],
            ['', '$apr1$abcdefgh$L.PT565ESX4Tp2bqNs7Ie.'],
            ['1234567890123456', '$apr1$abcdefgh$0BN03pNFq3IjPZPHbhtmm/'],
            ['12345678901234567', '$apr1$abcdefgh$mL6v8ElrVdzrp4WqWzYvo0'],
            ['secret', '$apr1$x$12YdXEY0/hH4rDNkmZupO0'],
            ['secret', '$apr1$./0Az9zZ$nY/zy0S9c9IfGuchVT52s1'],
        ];
        foreach ($vectors as [$password, $hash]) {
            $this->assertTrue(\pmssPanelSessionPasswordMatchesHash($password, $hash));
            $this->assertFalse(\pmssPanelSessionPasswordMatchesHash($password.'wrong', $hash));
            $this->assertFalse(\pmssPanelSessionPasswordMatchesHash($password."\0ignored", $hash));
            $this->assertFalse(\pmssPanelSessionPasswordMatchesHash($password, substr($hash, 0, -1).'z'));
        }
    }

    public function testHtpasswdBcryptAndSha256RemainSupported(): void
    {
        foreach ([password_hash('secret', PASSWORD_BCRYPT), crypt('secret', '$5$pmsspaneltest$')] as $hash) {
            $this->assertTrue(\pmssPanelSessionPasswordMatchesHash('secret', $hash));
            $this->assertFalse(\pmssPanelSessionPasswordMatchesHash('wrong', $hash));
        }
    }

    public function testHtpasswdApr1RejectsMalformedHashes(): void
    {
        $hash = '$apr1$abcdefgh$h9FWgUz3n9YxylKLlR5SQ/';
        foreach (['', '*0', '*1', '$apr1$', '$apr1$$h9FWgUz3n9YxylKLlR5SQ/',
            '$apr1$abcdefghi$h9FWgUz3n9YxylKLlR5SQ/', '$apr1$abcdefg!$h9FWgUz3n9YxylKLlR5SQ/',
            substr($hash, 0, -1), $hash.'x', $hash.'$', substr($hash, 0, -1).'!',
            $hash."\r", $hash."\n", $hash."\0"] as $malformed) {
            $this->assertFalse(\pmssPanelSessionPasswordMatchesHash('secret', $malformed));
        }
    }

    public function testApr1LoginPreservesPasswordCsrfAndSessionGuards(): void
    {
        $paths = $this->fixturePaths();
        $password = 'päss \'$"; `echo fixture` \\ end';
        $hash = '$apr1$abcdefgh$zNhXk28cvJIaE69oK8Unf/';
        $this->pmssWriteFile($paths['htpasswd'], 'fixtur01:'.$hash."\n");
        $csrf = \pmssPanelSessionCsrfEnsure($paths, 1700000000);
        $this->assertTrue(\pmssPanelSessionPasswordValid($paths, 'fixtur01', $password));
        $this->assertFalse(\pmssPanelSessionPasswordValid($paths, 'fixtur02', $password));
        foreach ([['password' => $password], ['csrf' => $csrf, 'password' => 'wrong']] as $request) {
            $failed = \pmssPanelSessionLoginAttempt($request, $paths, 'fixtur01', 1700000001);
            $this->assertFalse($failed['ok']);
            $this->pmssAssertArraySubsetSame(['status' => isset($request['csrf']) ? 401 : 403, 'headers' => []], $failed);
        }
        $this->assertSame(2, \pmssPanelSessionRead($paths)['failed']);
        $oldId = str_repeat('a', 64);
        $this->assertTrue(\pmssPanelSessionWrite($paths, array_replace(\pmssPanelSessionRead($paths), ['id' => $oldId])));
        $result = \pmssPanelSessionLoginAttempt(['csrf' => $csrf, 'password' => $password], $paths, 'fixtur01', 1700000002);
        $this->assertTrue($result['ok']);
        $this->pmssAssertArraySubsetSame(['status' => 302, 'oldSessionId' => $oldId], $result);
        $this->assertTrue($result['sessionId'] !== $oldId);
        $this->assertSame($result['sessionId'], \pmssPanelSessionRead($paths)['id']);
        $this->assertSame(0, \pmssPanelSessionRead($paths)['failed']);
        $this->assertSame(0600, fileperms($paths['session']) & 0777);
        $log = file_get_contents($paths['log']);
        $this->assertStringNotContainsString($password, $log);
        $this->assertStringNotContainsString($hash, $log);
    }

    public function testLoginRequiresCsrfTokenOnPost(): void
    {
        $paths = $this->fixturePaths();
        $this->writeHtpasswd($paths);

        $result = \pmssPanelSessionLoginAttempt(['password' => 'secret'], $paths, 'fixtur01', 1700000000);

        $this->assertFalse((bool) $result['ok']);
        $this->pmssAssertArraySubsetSame(['status' => 403, 'headers' => []], $result);
        $this->assertSame(1, \pmssPanelSessionRead($paths)['failed']);
    }

    public function testLoginRejectsWrongPasswordAndIncrementsFailedCounter(): void
    {
        $paths = $this->fixturePaths();
        $this->writeHtpasswd($paths);
        $csrf = \pmssPanelSessionCsrfEnsure($paths, 1700000000);

        $result = \pmssPanelSessionLoginAttempt([
            'csrf' => $csrf,
            'password' => 'wrong',
        ], $paths, 'fixtur01', 1700000001);

        $this->assertFalse((bool) $result['ok']);
        $this->pmssAssertArraySubsetSame(['status' => 401, 'headers' => []], $result);
        $this->assertSame(1, \pmssPanelSessionRead($paths)['failed']);
    }

    public function testSuccessfulLoginRegeneratesSessionIdAndWritesMode600SessionFile(): void
    {
        $paths = $this->fixturePaths();
        $this->writeHtpasswd($paths);
        $oldSessionId = str_repeat('a', 64);
        $csrf = str_repeat('b', 64);
        $this->assertTrue(\pmssPanelSessionWrite($paths, [
            'id' => $oldSessionId,
            'csrf' => $csrf,
            'created' => 1699999000,
            'seen' => 1699999000,
            'failed' => 3,
        ]));

        $result = \pmssPanelSessionLoginAttempt([
            'csrf' => $csrf,
            'password' => 'secret',
            'return' => '/user-fixtur01/stats.php',
        ], $paths, 'fixtur01', 1700000000);
        $session = \pmssPanelSessionRead($paths);

        $this->assertTrue((bool) $result['ok']);
        $this->pmssAssertArraySubsetSame(['status' => 302, 'oldSessionId' => $oldSessionId], $result);
        $this->assertMatches('/^[0-9a-f]{64}$/D', $result['sessionId']);
        $this->assertTrue($result['sessionId'] !== $oldSessionId, 'login must regenerate the session id');
        $this->pmssAssertArraySubsetSame(['id' => $result['sessionId'], 'failed' => 0], $session);
        $this->assertSame('/user-fixtur01/stats.php', $result['headers']['Location']);
        $this->assertSame(0600, fileperms($paths['session']) & 0777);
    }

    public function testSessionCookieHeadersCarryRequiredBrowserFlagsWithoutDomain(): void
    {
        $header = \pmssPanelSessionCookieHeader('fixtur01', str_repeat('c', 64), 1700000000);
        $delete = \pmssPanelSessionCookieDeleteHeader('fixtur01');

        foreach ([$header, $delete] as $cookieHeader) {
            $this->assertStringContainsAllStrings([
                'pmss_panel_session=',
                'Path=/user-fixtur01/',
                'Secure',
                'HttpOnly',
                'SameSite=Lax',
            ], $cookieHeader);
            $this->assertStringNotContainsString('Domain=', $cookieHeader);
        }
        $this->assertStringContainsString('Max-Age=28800', $header);
        $this->assertStringContainsString('Max-Age=0', $delete);
    }

    public function testReturnUrlIsScopedToTheSameUserPanel(): void
    {
        $this->assertSame('/user-fixtur01/stats.php', \pmssPanelSessionReturnUrl('fixtur01', '/user-fixtur01/stats.php'));
        $this->assertSame('/user-fixtur01/', \pmssPanelSessionReturnUrl('fixtur01', '/user-fixtur02/stats.php'));
        $this->assertSame('/user-fixtur01/', \pmssPanelSessionReturnUrl('fixtur01', 'https://example.test/user-fixtur01/'));
        $this->assertSame('/user-fixtur01/', \pmssPanelSessionReturnUrl('fixtur01', "//example.test/user-fixtur01/"));
    }

    /** Write a live logged-in session and return [session id, csrf token]. */
    private function liveSession(array $paths, int $created, int $seen): array
    {
        $session = ['id' => str_repeat('a', 64), 'csrf' => str_repeat('b', 64), 'created' => $created, 'seen' => $seen, 'failed' => 0];
        $this->assertTrue(\pmssPanelSessionWrite($paths, $session));
        return [$session['id'], $session['csrf']];
    }

    public function testRejectedLoginsNeverCountAsActivityForAnExistingSession(): void
    {
        $paths = $this->fixturePaths();
        $this->writeHtpasswd($paths);
        $now = 1700000000;
        foreach ([60, 1800, 1801] as $age) {
            [$id, $csrf] = $this->liveSession($paths, $now - 3600, $now - $age);
            foreach ([403 => [], 401 => ['csrf' => $csrf, 'password' => 'wrong']] as $status => $request) {
                $result = \pmssPanelSessionLoginAttempt($request, $paths, 'fixtur01', $now);
                $this->assertSame($status, $result['status']);
                $session = \pmssPanelSessionRead($paths);
                $this->pmssAssertArraySubsetSame(['id' => $id, 'created' => $now - 3600, 'seen' => $now - $age], $session);
                $this->assertSame($age <= 1800, \pmssPanelSessionCookieValid($session, $id, $now));
            }
            $this->assertSame(2, $session['failed']);
        }
    }

    public function testReplacingMissingFormTokenDoesNotStartANewLifetime(): void
    {
        $paths = $this->fixturePaths();
        $now = 1700000000;
        $id = str_repeat('a', 64);
        foreach ([[$now - 30000, $now], [$now - 4000, $now - 1801], [0, 0]] as [$created, $seen]) {
            $this->assertTrue(\pmssPanelSessionWrite($paths, compact('id', 'created', 'seen')));
            $token = \pmssPanelSessionCsrfEnsure($paths, $now);
            $session = \pmssPanelSessionRead($paths);
            $this->assertTrue(\pmssPanelSessionCsrfValid($session, $token));
            $this->assertFalse(\pmssPanelSessionCookieValid($session, $id, $now));
        }
    }

    public function testLogoutWithoutLiveSessionCookieChangesNothing(): void
    {
        // The login page is public and shows the live session's CSRF token, so the token alone proves nothing.
        $paths = $this->fixturePaths();
        $now = 1700000000;
        [$id, $csrf] = $this->liveSession($paths, $now - 600, $now - 60);
        $before = file_get_contents($paths['session']);
        $cases = [
            'no cookie, GET' => ['GET', [], []],
            'no cookie, POST with the live token' => ['POST', [], ['csrf' => $csrf]],
            'wrong cookie, POST with the live token' => ['POST', ['pmss_panel_session' => str_repeat('c', 64)], ['csrf' => $csrf]],
            'malformed cookie' => ['POST', ['pmss_panel_session' => 'deleted'], ['csrf' => $csrf]],
            'array cookie' => ['POST', ['pmss_panel_session' => [$id]], ['csrf' => $csrf]],
        ];
        foreach ($cases as $label => [$method, $cookies, $request]) {
            $result = \pmssPanelSessionLogoutAttempt($method, $cookies, $request, $paths, 'fixtur01', $now);
            $this->assertSame(302, $result['status'], $label);
            $this->assertSame(['Location' => '/user-fixtur01/panelSessionLogin.php'], $result['headers'], $label.' must not clear the owner cookie');
            $this->assertFalse($result['done'], $label);
            $this->assertSame($before, file_get_contents($paths['session']), $label.' must leave the session alone');
        }
    }

    public function testLogoutIgnoresExpiredSessions(): void
    {
        $paths = $this->fixturePaths();
        $now = 1700000000;
        foreach ([[$now - 40000, $now - 60], [$now - 4000, $now - 1801]] as [$created, $seen]) {
            [$id, $csrf] = $this->liveSession($paths, $created, $seen);
            $result = \pmssPanelSessionLogoutAttempt('POST', ['pmss_panel_session' => $id], ['csrf' => $csrf], $paths, 'fixtur01', $now);
            $this->assertSame(302, $result['status']);
            $this->assertFalse($result['done']);
            $this->assertTrue(is_file($paths['session']));
        }
    }

    public function testLogoutGetShowsTheFormAndPostNeedsTheSessionToken(): void
    {
        $paths = $this->fixturePaths();
        $now = 1700000000;
        [$id, $csrf] = $this->liveSession($paths, $now - 600, $now - 60);
        $cookies = ['pmss_panel_session' => $id];

        $get = \pmssPanelSessionLogoutAttempt('GET', $cookies, [], $paths, 'fixtur01', $now);
        $this->assertSame(200, $get['status']);
        $this->assertSame($csrf, $get['csrf']);
        $this->assertFalse($get['done']);
        $this->assertTrue(is_file($paths['session']));

        foreach ([[], ['csrf' => 'wrong'], ['csrf' => [$csrf]]] as $request) {
            $post = \pmssPanelSessionLogoutAttempt('POST', $cookies, $request, $paths, 'fixtur01', $now);
            $this->assertSame(403, $post['status']);
            $this->assertFalse($post['done']);
            $this->assertTrue(is_file($paths['session']));
        }
    }

    public function testOwnerLogoutDeletesTheSessionAndClearsTheCookie(): void
    {
        $paths = $this->fixturePaths();
        $now = 1700000000;
        [$id, $csrf] = $this->liveSession($paths, $now - 600, $now - 60);

        $result = \pmssPanelSessionLogoutAttempt('POST', ['pmss_panel_session' => $id], ['csrf' => $csrf], $paths, 'fixtur01', $now);

        $this->assertSame(302, $result['status']);
        $this->assertTrue($result['done']);
        $this->assertSame('/user-fixtur01/panelSessionLogin.php', $result['headers']['Location']);
        $this->assertStringContainsString('Max-Age=0', $result['headers']['Set-Cookie']);
        $this->assertFalse(file_exists($paths['session']));
    }
    public function testEveryRecordWriterRefusesWhileAnotherRequestHoldsTheLockAndWorksOnceItIsFree(): void
    {
        $paths = $this->fixturePaths();
        $this->writeHtpasswd($paths);
        $now = 1700000000;
        $paths['lockWait'] = 0.05;

        try {
            $this->panelSessionLockHold($paths['dir'].'/panel-session.lock');
            // No record yet: a form token and a failed count both need the lock, and neither may write without it.
            $this->assertSame('', \pmssPanelSessionCsrfEnsure($paths, $now));
            $this->assertSame(0, \pmssPanelSessionFailedIncrement($paths, $now));
            $this->assertFalse(file_exists($paths['session']), 'a refused writer must not create the record');

            // A live record: sign-in and sign-out are refused, and the record stays byte for byte.
            [$id, $csrf] = $this->liveSession($paths, $now - 600, $now - 60);
            $before = file_get_contents($paths['session']);
            $login = \pmssPanelSessionLoginAttempt(['csrf' => $csrf, 'password' => 'secret'], $paths, 'fixtur01', $now);
            $this->pmssAssertArraySubsetSame(['ok' => false, 'status' => 503, 'headers' => []], $login);
            $logout = \pmssPanelSessionLogoutAttempt('POST', ['pmss_panel_session' => $id], ['csrf' => $csrf], $paths, 'fixtur01', $now);
            $this->assertSame(['status' => 503, 'headers' => [], 'done' => false, 'csrf' => ''], $logout);
            $this->assertSame(0, \pmssPanelSessionFailedIncrement($paths, $now));
            $this->assertSame($before, file_get_contents($paths['session']), 'the record must be untouched while the lock is held elsewhere');
        } finally {
            $this->panelSessionLockRelease();
        }

        // The lock is free: the same calls now act on the record as it is.
        $login = \pmssPanelSessionLoginAttempt(['csrf' => $csrf, 'password' => 'secret'], $paths, 'fixtur01', $now);
        $this->assertTrue($login['ok']);
        $this->assertSame($id, $login['oldSessionId']);
        $this->assertSame(1, \pmssPanelSessionFailedIncrement($paths, $now));
        $fresh = \pmssPanelSessionRead($paths);
        $logout = \pmssPanelSessionLogoutAttempt('POST', ['pmss_panel_session' => $login['sessionId']], ['csrf' => $fresh['csrf']], $paths, 'fixtur01', $now);
        $this->assertTrue($logout['done']);
        $this->assertFalse(file_exists($paths['session']));
        $this->assertMatches('/^[0-9a-f]{64}$/D', \pmssPanelSessionCsrfEnsure($paths, $now), 'a token is created once the lock is free');
    }

    public function testTheLockFileIsPrivateAndWritersLeaveNoStrayFiles(): void
    {
        $paths = $this->fixturePaths();
        $this->writeHtpasswd($paths);
        $now = 1700000000;

        $csrf = \pmssPanelSessionCsrfEnsure($paths, $now);
        \pmssPanelSessionFailedIncrement($paths, $now);
        $login = \pmssPanelSessionLoginAttempt(['csrf' => $csrf, 'password' => 'secret'], $paths, 'fixtur01', $now);
        $this->assertTrue($login['ok']);

        $this->assertSame(0600, fileperms($paths['dir'].'/panel-session.lock') & 0777);
        $this->assertSame(0600, fileperms($paths['session']) & 0777);
        $names = array_values(array_diff(scandir($paths['dir']) ?: [], ['.', '..', '.htpasswd', 'error.log']));
        sort($names);
        $this->assertSame(['panel-session', 'panel-session.lock'], $names);
    }

    public function testSeenIsStoredAsTenDigitsSoTheGateCanRefreshItInPlace(): void
    {
        $paths = $this->fixturePaths();
        $id = str_repeat('a', 64);
        $sizes = [];
        foreach ([[0, '0000000000'], [100, '0000000100'], [1700000000, '1700000000'], [1700003599, '1700003599']] as [$seen, $field]) {
            $this->assertTrue(\pmssPanelSessionWrite($paths, ['id' => $id, 'csrf' => str_repeat('b', 64), 'created' => 1699999000, 'seen' => $seen, 'failed' => 3]));
            $raw = (string) file_get_contents($paths['session']);
            $this->assertStringContainsString("\ncreated=1699999000\nseen=".$field."\nfailed=3\n", $raw);
            $this->assertSame($seen, \pmssPanelSessionRead($paths)['seen']);
            $sizes[strlen($raw)] = true;
        }
        $this->assertSame(1, count($sizes), 'the record keeps one byte length whatever the seen value, so an in-place refresh never shifts a field');
    }

    public function testASecondLoginReplacesTheFirstSessionAndOnlyTheSecondCookieActs(): void
    {
        $paths = $this->fixturePaths();
        $this->writeHtpasswd($paths);
        $now = 1700000000;

        $first = \pmssPanelSessionLoginAttempt(['csrf' => \pmssPanelSessionCsrfEnsure($paths, $now), 'password' => 'secret'], $paths, 'fixtur01', $now);
        $second = \pmssPanelSessionLoginAttempt(['csrf' => \pmssPanelSessionRead($paths)['csrf'], 'password' => 'secret'], $paths, 'fixtur01', $now + 5);
        $this->assertTrue($first['ok'] && $second['ok']);
        $this->assertSame($first['sessionId'], $second['oldSessionId']);

        $record = \pmssPanelSessionRead($paths);
        $this->assertSame($second['sessionId'], $record['id']);
        $this->assertFalse(\pmssPanelSessionCookieValid($record, $first['sessionId'], $now + 6));
        $this->assertTrue(\pmssPanelSessionCookieValid($record, $second['sessionId'], $now + 6));
        // The first cookie is stale: it cannot sign the second session out, and nothing is cleared.
        $stale = \pmssPanelSessionLogoutAttempt('POST', ['pmss_panel_session' => $first['sessionId']], ['csrf' => $record['csrf']], $paths, 'fixtur01', $now + 6);
        $this->assertSame(['status' => 302, 'headers' => ['Location' => '/user-fixtur01/panelSessionLogin.php'], 'done' => false, 'csrf' => ''], $stale);
        $this->assertSame($record, \pmssPanelSessionRead($paths));
    }

    public function testACounterWriteAfterSignOutKeepsNoSessionId(): void
    {
        $paths = $this->fixturePaths();
        $now = 1700000000;
        [$id, $csrf] = $this->liveSession($paths, $now - 600, $now - 60);
        $this->assertTrue(\pmssPanelSessionLogoutAttempt('POST', ['pmss_panel_session' => $id], ['csrf' => $csrf], $paths, 'fixtur01', $now)['done']);

        $this->assertSame(1, \pmssPanelSessionFailedIncrement($paths, $now + 1));

        $record = \pmssPanelSessionRead($paths);
        $this->assertSame('', (string) ($record['id'] ?? ''), 'a counter write must not carry the old id forward');
        $this->assertFalse(\pmssPanelSessionCookieValid($record, $id, $now + 2));
    }
}
