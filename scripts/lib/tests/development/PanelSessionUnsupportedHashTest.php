<?php
/** Cover stored-format diagnostics without changing panel authentication decisions. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/configureSettings.php';

final class PanelSessionUnsupportedHashTest extends TestCase
{
    // Synthetic yescrypt-shaped value: PHP has no yescrypt, so any value with this prefix is an uncheckable format.
    private const YESCRYPT = '$y$j9T$fixturesalt$fixturehash';
    private const FORMAT_MESSAGE = 'The stored password format cannot be checked here. Nothing was changed. The account password has to be set again.';
    private const PASSWORD_MESSAGE = 'The password you entered was not accepted. Nothing was changed.';

    /** A valid 60-character bcrypt of 'secret', made at run time; a short or malformed hash counts as uncheckable. */
    private static function bcrypt(): string
    {
        static $hash = null;
        return $hash ?? ($hash = password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]));
    }

    /** The apr1 hash of 'secret' with a fixed salt; its independent vectors are in PanelSessionCustomerLoginTest. */
    private static function apr1(): string
    {
        return \pmssPanelSessionApr1Hash('secret', 'abcdefgh');
    }

    private function fixture(string $hash): array
    {
        $home = $this->pmssEnsureDir($this->pmssMakeTempDir('pmss-panel-hash-').'/fixtur01');
        $this->pmssEnsureDir($home.'/.lighttpd');
        $paths = \pmssPanelSessionPaths($home);
        $this->pmssWriteFile($paths['htpasswd'], 'fixtur01:'.$hash."\n");
        return [$home, $paths];
    }

    public function testVerifierFlagOnlyDescribesUnusableStoredFormats(): void
    {
        foreach ([
            ['test', self::YESCRYPT, false, true],
            ['wrong', self::bcrypt(), false, false],
            ['secret', self::bcrypt(), true, false],
            ['secret', self::apr1(), true, false],
            ['wrong', self::apr1(), false, false],
            ["secret\0ignored", self::apr1(), false, false],
            ['secret', '$apr1$broken', false, true],
            ['secret', '*0', false, true],
            ['secret', '*1', false, true],
            ['secret', '', false, false],
            ['secret', self::apr1()."\n", false, false],
            // Computed here so the vectors match whichever PHP runs the suite (7.3 baseline and 8.x).
            ['wrong', crypt('secret', 'ab'), false, false],
            ['secret', crypt('secret', 'ab'), true, false],
            ['wrong', crypt('secret', '$6$saltsalt$'), false, false],
            ['secret', crypt('secret', '$6$saltsalt$'), true, false],
            ['wrong', substr(self::bcrypt(), 0, 40), false, true],
        ] as [$password, $hash, $accepted, $unsupported]) {
            $flag = !$unsupported;
            $this->assertSame($accepted, \pmssPanelSessionPasswordMatchesHash($password, $hash, $flag));
            $this->assertSame($unsupported, $flag);
        }
        [$home, $paths] = $this->fixture(self::YESCRYPT);
        $flag = true;
        $this->assertFalse(\pmssPanelSessionPasswordValid($paths, 'fixtur02', 'test', $flag));
        $this->assertFalse($flag, 'a missing account hash is not an unsupported format');
    }

    public function testConfigureRefusesUnsupportedHashesBeforeEveryGatedAction(): void
    {
        foreach ([self::YESCRYPT, '$apr1$broken'] as $hash) {
            [$home, $paths] = $this->fixture($hash);
            $before = ['.customFrames' => "# kept\n", '.rtorrent.rc.custom' => "old\n",
                '.rtorrent.rc.custom.prev' => "previous\n", '.request-web-certs' => "default\n"];
            foreach ($before as $name => $content) $this->pmssWriteFile($home.'/'.$name, $content);
            $actions = array_merge(['customFrames', 'rtorrentCustom', 'rtorrentRestore', 'webCertsUsername',
                'torrentClientSwitch', 'hermesShowLogin', 'pikkumiesHermesShowLogin'], \pmssAppOwnerSettingsActions());
            $request = ['password' => 'test', 'content' => 'new', 'rows' => [], 'ctAcknowledged' => 1];
            foreach ($actions as $action) {
                $result = \pmssConfigureActionApply($home, $action, $request);
                $this->assertSame(['ok' => false, 'status' => 403, 'message' => self::FORMAT_MESSAGE], $result);
            }
            foreach ($before as $name => $content) $this->assertSame($content, file_get_contents($home.'/'.$name));
            $this->assertFalse(file_exists($home.'/.config'));
            $this->assertSame('fixtur01:'.$hash."\n", file_get_contents($paths['htpasswd']));
            $log = file_get_contents($paths['log']);
            $this->assertStringContainsString('status=fail reason=unsupported-hash', $log);
            $this->assertStringNotContainsString('status=ok', $log);
            $this->assertStringNotContainsString($hash, $log);
            $this->assertStringNotContainsString('test', $log);
        }
    }

    public function testWrongBcryptPasswordAndMissingInputKeepGenericConfigureText(): void
    {
        foreach ([self::bcrypt(), self::YESCRYPT] as $hash) {
            [$home, $paths] = $this->fixture($hash);
            $requests = [[], ['password' => ['test']]];
            if ($hash === self::bcrypt()) $requests[] = ['password' => 'wrong'];
            foreach ($requests as $request) {
                $result = \pmssConfigureActionApply($home, 'rtorrentCustom', $request + ['content' => 'new']);
                $this->assertSame(['ok' => false, 'status' => 403, 'message' => self::PASSWORD_MESSAGE], $result);
                $this->assertFalse(file_exists($home.'/.rtorrent.rc.custom'));
            }
            $this->assertStringNotContainsString('reason=unsupported-hash', file_get_contents($paths['log']));
            $this->assertStringNotContainsString('wrong', file_get_contents($paths['log']));
        }
    }

    public function testSignInKeepsGenericTextCsrfGateAndFailedCounter(): void
    {
        foreach ([self::YESCRYPT, '$apr1$broken', self::bcrypt()] as $hash) {
            [$home, $paths] = $this->fixture($hash);
            $csrf = \pmssPanelSessionCsrfEnsure($paths, 1700000000);
            $csrfFailure = \pmssPanelSessionLoginAttempt(['password' => 'test'], $paths, 'fixtur01', 1700000001);
            $this->assertSame(403, $csrfFailure['status']);
            $this->assertStringNotContainsString('unsupported-hash', file_get_contents($paths['log']));
            $result = \pmssPanelSessionLoginAttempt(['password' => 'test', 'csrf' => $csrf], $paths, 'fixtur01', 1700000002);
            $this->assertSame(['ok' => false, 'status' => 401, 'headers' => [], 'message' => 'Invalid password', 'failed' => 2], $result);
            $session = \pmssPanelSessionRead($paths);
            $this->assertSame('', $session['id']);
            $this->assertSame(2, $session['failed']);
            $log = file_get_contents($paths['log']);
            $this->assertStringContainsString('login status=fail reason=password failed=2', $log);
            $this->assertSame($hash !== self::bcrypt(), strpos($log, 'reason=unsupported-hash') !== false);
            $this->assertStringNotContainsString($hash, $log);
            $this->assertStringNotContainsString('test', $log);
            $this->assertSame('fixtur01:'.$hash."\n", file_get_contents($paths['htpasswd']));
        }
    }
}
