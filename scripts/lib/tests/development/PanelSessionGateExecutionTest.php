<?php
/**
 * Behavioural test for the mod_magnet panel session gate.
 *
 * A test that only matched source text is how the invalid Lua pattern shipped
 * green (issue #963): the PCRE idiom
 * "($|/)" is the literal text "$|/" in a Lua pattern, so panel_user() returned
 * nil on every real path and the whole gate was inert. This test executes the
 * real panelSessionGate.lua under a stubbed `lighty` global and asserts the
 * decisions it reaches, so a regression in the covered paths fails
 * the suite rather than passing on a source string.
 *
 * Requires a Lua interpreter (lua5.4/lua5.3/lua5.1/lua/luajit). When none is present the
 * tests fail: a skipped authentication-gate test is not a pass. CI and the dev
 * container install lua5.4 (Dockerfile, .github/workflows/ci.yml).
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class PanelSessionGateExecutionTest extends TestCase
{
    /** Locate an available Lua interpreter, or null when none is installed. */
    private function luaBinary(): ?string
    {
        foreach (['lua5.4', 'lua5.3', 'lua5.1', 'lua', 'luajit'] as $candidate) {
            if (trim((string) @shell_exec('command -v '.escapeshellarg($candidate).' 2>/dev/null')) !== '') {
                return $candidate;
            }
        }
        return null;
    }

    /** Emit a Lua-safe double-quoted string literal for a test-controlled value. */
    private function luaQuote(string $value): string
    {
        $out = '';
        $length = strlen($value);
        for ($i = 0; $i < $length; $i++) {
            $char = $value[$i];
            if ($char === '\\') {
                $out .= '\\\\';
            } elseif ($char === '"') {
                $out .= '\\"';
            } elseif ($char === "\n") {
                $out .= '\\n';
            } elseif ($char === "\r") {
                $out .= '\\r';
            } else {
                $out .= $char;
            }
        }
        return '"'.$out.'"';
    }

    /**
     * Run the gate for one request and return its outcome.
     *
     * @param array<string,string> $headers
     * @param string $session content of fixtur01's session file, read while the clock stands at 1000000; '' = no file
     * @return array{rc:string,remote_user:string,auth:string,location:string,seen:string,err:string}
     */
    private function runGate(string $luaBinary, string $path, array $headers, string $session = ''): array
    {
        $gate = $this->pmssRepoPath('scripts/lib/lighttpd/panelSessionGate.lua');

        $requestLines = '';
        foreach ($headers as $name => $value) {
            $requestLines .= '  ['.$this->luaQuote((string) $name).'] = '.$this->luaQuote((string) $value).",\n";
        }

        // Stub only what the gate reads; silence its log_event print() so stdout
        // carries just our markers. dofile() returns the chunk's `return` value.
        $driver = "print = function() end\n"
            ."os.time = function() return 1000000 end\n"
            ."local session = ".$this->luaQuote($session)."\n"
            ."io.open = function(path, mode)\n"
            ."  if path ~= \"/home/fixtur01/.lighttpd/panel-session\" or session == \"\" then return nil, \"absent\" end\n"
            ."  if mode == \"w\" then session = \"\" end\n"
            ."  return { read = function() return session end, close = function() end, write = function(_, text) session = session .. text end }\n"
            ."end\n"
            ."local reqEnv = {}\n"
            ."lighty = {\n"
            ."  req_env = reqEnv,\n"
            ."  request = {\n".$requestLines."  },\n"
            ."  env = { [\"uri.path\"] = ".$this->luaQuote($path)." },\n"
            ."  header = {},\n"
            ."}\n"
            ."local ok, rc = pcall(dofile, ".$this->luaQuote($gate).")\n"
            ."if not ok then io.write(\"ERR=\"..tostring(rc)..\"\\n\") os.exit(0) end\n"
            ."io.write(\"RC=\"..tostring(rc)..\"\\n\")\n"
            ."io.write(\"REMOTE_USER=\"..tostring(reqEnv[\"REMOTE_USER\"])..\"\\n\")\n"
            ."io.write(\"AUTH=\"..tostring(reqEnv[\"PMSS_PANEL_AUTH\"])..\"\\n\")\n"
            ."io.write(\"LOCATION=\"..tostring(lighty.header[\"Location\"])..\"\\n\")\n"
            ."io.write(\"SEEN=\"..tostring(session:match(\"seen=(%d+)\"))..\"\\n\")\n";

        $dir = $this->pmssMakeTempDir('panelgate');
        $driverPath = $dir.'/driver.lua';
        file_put_contents($driverPath, $driver);

        $output = (string) @shell_exec($luaBinary.' '.escapeshellarg($driverPath).' 2>&1');
        $result = ['rc' => '', 'remote_user' => '', 'auth' => '', 'location' => '', 'seen' => '', 'err' => ''];
        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            if (strpos($line, 'RC=') === 0) {
                $result['rc'] = substr($line, 3);
            } elseif (strpos($line, 'REMOTE_USER=') === 0) {
                $result['remote_user'] = substr($line, 12);
            } elseif (strpos($line, 'AUTH=') === 0) {
                $result['auth'] = substr($line, 5);
            } elseif (strpos($line, 'LOCATION=') === 0) {
                $result['location'] = substr($line, 9);
            } elseif (strpos($line, 'SEEN=') === 0) {
                $result['seen'] = substr($line, 5);
            } elseif (strpos($line, 'ERR=') === 0) {
                $result['err'] = substr($line, 4);
            }
        }
        return $result;
    }

    public function testGateResolvesPanelUserAndReachesTheLoginHandler(): void
    {
        $lua = $this->luaBinary();
        if ($lua === null) {
            $this->fail('no Lua interpreter (lua5.4/lua5.3/lua5.1/lua/luajit) available; CI and the dev container install lua5.4');
        }

        // The public login handler under a matched user: the gate resolves the
        // user and hands the request on. Under the old pattern panel_user() was
        // nil here and REMOTE_USER was never set.
        $result = $this->runGate($lua, '/user-bob/panelSessionLogin.php', []);
        $this->assertSame('', $result['err'], 'gate raised a Lua error: '.$result['err']);
        $this->assertSame('bob', $result['remote_user'], 'login handler must resolve the panel user');
        $this->assertSame('login', $result['auth']);
    }

    public function testGateRedirectsHtmlVisitorWithoutSessionToLogin(): void
    {
        $lua = $this->luaBinary();
        if ($lua === null) {
            $this->fail('no Lua interpreter (lua5.4/lua5.3/lua5.1/lua/luajit) available; CI and the dev container install lua5.4');
        }

        // No cookie, no Authorization, Accept: text/html -> redirect to login (302).
        $result = $this->runGate($lua, '/user-bob/', ['Accept' => 'text/html']);
        $this->assertSame('302', $result['rc'], 'html visitor with no session must be redirected to login');
        $this->assertSame('/user-bob/panelSessionLogin.php?return=/user-bob/', $result['location']);

        // The bare "/user-bob" form (no trailing slash) must match too — this is the
        // end-of-string case the original "$" anchor was meant to cover.
        $result = $this->runGate($lua, '/user-bob', ['Accept' => 'text/html']);
        $this->assertSame('302', $result['rc'], 'bare /user-<name> must also be recognised');
    }

    /** A login lasts 8 hours at most and 30 minutes without use; every other cookie is sent to the login page. */
    public function testGateAcceptsTheSessionCookieOnlyWithinItsLifetime(): void
    {
        $lua = $this->luaBinary();
        if ($lua === null) {
            throw new SkipTest('no Lua interpreter (lua5.4/lua5.3/lua5.1/lua) available');
        }

        $id = str_repeat('a1', 32);
        $file = static function ($created, $seen) use ($id): string { return "id=$id\ncsrf=c\ncreated=$created\nseen=$seen\nfailed=0\n"; };
        $cases = [ // session file, cookie, accepted
            'fresh' => [$file(999990, 999995), $id, true],
            'at both limits' => [$file(1000000 - 28800, 1000000 - 1800), $id, true],
            'older than 8 hours' => [$file(1000000 - 28801, 999999), $id, false],
            'unused for over 30 minutes' => [$file(990000, 1000000 - 1801), $id, false],
            'created in the future' => [$file(1000001, 1000001), $id, false],
            'no creation time' => ["id=$id\nseen=999999\n", $id, false],
            'another id' => [$file(999990, 999995), str_repeat('b2', 32), false],
            'a short id on both sides' => [str_replace($id, 'a1', $file(999990, 999995)), 'a1', false],
            'no session file' => ['', $id, false],
        ];
        foreach ($cases as $name => [$session, $cookie, $accepted]) {
            $result = $this->runGate($lua, '/user-fixtur01/', ['Accept' => 'text/html', 'Cookie' => 'x=1; pmss_panel_session='.$cookie], $session);
            $this->assertSame('', $result['err'], $name);
            $this->assertSame($accepted ? ['nil', 'fixtur01', 'cookie', '1000000'] : ['302', 'nil', 'nil'],
                array_slice([$result['rc'], $result['remote_user'], $result['auth'], $result['seen']], 0, $accepted ? 4 : 3), $name);
        }
    }

    /** Without a session only the login and logout pages are handed on. */
    public function testGateOpensOnlyTheLoginAndLogoutPages(): void
    {
        $lua = $this->luaBinary();
        if ($lua === null) {
            throw new SkipTest('no Lua interpreter (lua5.4/lua5.3/lua5.1/lua) available');
        }

        foreach (['panelSessionLogin.php' => 'login', 'panelSessionLogout.php' => 'login', 'panelSessionLogin.php/x' => 'nil',
            'sub/panelSessionLogin.php' => 'nil', 'index.php' => 'nil'] as $page => $auth) {
            $result = $this->runGate($lua, '/user-fixtur01/'.$page, []);
            $this->assertSame(['nil', $auth === 'login' ? 'fixtur01' : 'nil', $auth], [$result['rc'], $result['remote_user'], $result['auth']], $page);
        }
    }

    public function testGateDelegatesWhenBasicCredentialsArePresent(): void
    {
        $lua = $this->luaBinary();
        if ($lua === null) {
            $this->fail('no Lua interpreter (lua5.4/lua5.3/lua5.1/lua/luajit) available; CI and the dev container install lua5.4');
        }

        // A request already carrying Basic credentials is handed to the htpasswd
        // path (return nil), not redirected.
        $result = $this->runGate($lua, '/user-bob/', ['Authorization' => 'Basic Zm9vOmJhcg==']);
        $this->assertSame('nil', $result['rc'], 'a request with Basic credentials must delegate');
    }

    public function testGateIgnoresNonPanelPaths(): void
    {
        $lua = $this->luaBinary();
        if ($lua === null) {
            $this->fail('no Lua interpreter (lua5.4/lua5.3/lua5.1/lua/luajit) available; CI and the dev container install lua5.4');
        }

        // A path that is not /user-<name> must delegate untouched and never set
        // REMOTE_USER, so the gate cannot authenticate the wrong account.
        $result = $this->runGate($lua, '/webdav-bob/file', ['Accept' => 'text/html']);
        $this->assertSame('nil', $result['rc']);
        $this->assertSame('nil', $result['remote_user'], 'non-panel paths must not set REMOTE_USER');

        foreach (['/user-', '/user-Bob/'] as $path) {
            $result = $this->runGate($lua, $path, ['Accept' => 'text/html']);
            $this->assertSame('nil', $result['rc'], 'invalid panel user must delegate: '.$path);
            $this->assertSame('nil', $result['remote_user'], 'invalid panel user must not set REMOTE_USER: '.$path);
        }
    }
}
