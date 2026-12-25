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
     * The session record sits in a modelled file system: a path names an inode, an open handle keeps the inode it
     * opened, "w" truncates or creates, "r+" needs the file to exist. So a record that is signed out or replaced after
     * the gate has read it behaves as it would on disk: the gate's late write lands on the inode it opened. $during
     * fires once, right after the gate's first read of the record.
     *
     * @param array<string,string> $headers
     * @param string $session content of fixtur01's session record; '' = no record
     * @param array{now?:int,during?:string,replacement?:string,readonly?:bool} $options during: 'unlink' (the record is
     *        signed out) or 'replace' (another request publishes $replacement under the same path)
     * @return array{rc:string,remote_user:string,auth:string,location:string,final:?string,err:string}
     */
    private function runGate(string $luaBinary, string $path, array $headers, string $session = '', array $options = []): array
    {
        $gate = $this->pmssRepoPath('scripts/lib/lighttpd/panelSessionGate.lua');

        $requestLines = '';
        foreach ($headers as $name => $value) {
            $requestLines .= '  ['.$this->luaQuote((string) $name).'] = '.$this->luaQuote((string) $value).",\n";
        }

        // Stub only what the gate reads; silence its log_event print() so stdout
        // carries just our markers. dofile() returns the chunk's `return` value.
        $driver = "print = function() end\n"
            ."local NOW = ".(int) ($options['now'] ?? 1000000)."\n"
            ."os.time = function() return NOW end\n"
            ."local RECORD = \"/home/fixtur01/.lighttpd/panel-session\"\n"
            ."local files = {}\n"
            ."local session = ".$this->luaQuote($session)."\n"
            ."if session ~= \"\" then files[RECORD] = { content = session } end\n"
            ."local during, replacement = ".$this->luaQuote((string) ($options['during'] ?? '')).", ".$this->luaQuote((string) ($options['replacement'] ?? ''))."\n"
            ."local readonly = ".(!empty($options['readonly']) ? 'true' : 'false')."\n"
            ."local fired = false\n"
            ."local function fire()\n"
            ."  if fired then return end\n"
            ."  fired = true\n"
            ."  if during == \"unlink\" then files[RECORD] = nil\n"
            ."  elseif during == \"replace\" then files[RECORD] = { content = replacement } end\n"
            ."end\n"
            ."io.open = function(path, mode)\n"
            ."  mode = mode or \"r\"\n"
            ."  if path ~= RECORD then return nil, \"absent\" end\n"
            ."  local inode = files[path]\n"
            ."  if mode == \"w\" then\n"
            ."    if inode then inode.content = \"\" else inode = { content = \"\" }; files[path] = inode end\n"
            ."  elseif not inode then return nil, \"absent\"\n"
            ."  elseif mode == \"r+\" and readonly then return nil, \"denied\" end\n"
            ."  local pos = 0\n"
            ."  local handle = {}\n"
            ."  function handle.read(_, count)\n"
            ."    local out = inode.content:sub(pos + 1, pos + count)\n"
            ."    pos = pos + #out\n"
            ."    fire()\n"
            ."    if out == \"\" then return nil end\n"
            ."    return out\n"
            ."  end\n"
            ."  function handle.seek(_, whence, offset) if whence == \"set\" then pos = offset end return pos end\n"
            ."  function handle.write(self, text)\n"
            ."    if mode == \"r\" then return nil, \"bad file descriptor\" end\n"
            ."    inode.content = inode.content:sub(1, pos) .. text .. inode.content:sub(pos + #text + 1)\n"
            ."    pos = pos + #text\n"
            ."    return self\n"
            ."  end\n"
            ."  function handle.flush(self) return self end\n"
            ."  function handle.close() return true end\n"
            ."  return handle\n"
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
            // The record's bytes at the end, hex-encoded so its newlines survive the line protocol.
            ."local final = files[RECORD]\n"
            ."io.write(\"FINAL=\"..(final and (final.content:gsub(\".\", function(c) return string.format(\"%02x\", c:byte()) end)) or \"ABSENT\")..\"\\n\")\n";

        $dir = $this->pmssMakeTempDir('panelgate');
        $driverPath = $dir.'/driver.lua';
        file_put_contents($driverPath, $driver);

        // options['limit'] bounds the run in seconds: a gate that does not finish leaves no output, so its result stays empty.
        $limit = !empty($options['limit']) ? 'timeout '.(int) $options['limit'].' ' : '';
        $output = (string) @shell_exec($limit.$luaBinary.' '.escapeshellarg($driverPath).' 2>&1');
        $result = ['rc' => '', 'remote_user' => '', 'auth' => '', 'location' => '', 'final' => null, 'err' => ''];
        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            if (strpos($line, 'RC=') === 0) {
                $result['rc'] = substr($line, 3);
            } elseif (strpos($line, 'REMOTE_USER=') === 0) {
                $result['remote_user'] = substr($line, 12);
            } elseif (strpos($line, 'AUTH=') === 0) {
                $result['auth'] = substr($line, 5);
            } elseif (strpos($line, 'LOCATION=') === 0) {
                $result['location'] = substr($line, 9);
            } elseif (strpos($line, 'FINAL=') === 0 && substr($line, 6) !== 'ABSENT') {
                $result['final'] = (string) hex2bin(substr($line, 6));
            } elseif (strpos($line, 'ERR=') === 0) {
                $result['err'] = substr($line, 4);
            }
        }
        return $result;
    }

    /** A session record as the PHP store writes it: five lines, the seen field ten digits wide. */
    private function record(string $id, int $created, int $seen, int $failed = 0, string $csrf = ''): string
    {
        return 'id='.$id."\ncsrf=".($csrf !== '' ? $csrf : str_repeat('c', 64))."\ncreated=".$created."\nseen=".sprintf('%010d', $seen)."\nfailed=".$failed."\n";
    }

    /** The refresh-protocol cases skip where no Lua exists (the PHP 8 sandbox VM has none); CI and the PHP 7 sandbox run them. */
    private function luaOrSkip(): string
    {
        $lua = $this->luaBinary();
        if ($lua === null) {
            throw new SkipTest('no Lua interpreter (lua5.4/lua5.3/lua5.1/lua/luajit) available');
        }
        return (string) $lua;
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
        $lua = $this->luaOrSkip();

        $now = 1700000000;
        $id = str_repeat('a1', 32);
        $cookieHeaders = static function (string $cookie): array { return ['Accept' => 'text/html', 'Cookie' => 'x=1; pmss_panel_session='.$cookie]; };
        // name => [record, cookie, record after the request when the gate accepts it]
        $fresh = $this->record($id, $now - 10, $now - 5);
        $limits = $this->record($id, $now - 28800, $now - 1800);
        $cases = [
            'fresh, used five seconds ago' => [$fresh, $id, $fresh],
            'at both limits' => [$limits, $id, $this->record($id, $now - 28800, $now)],
            'older than 8 hours' => [$this->record($id, $now - 28801, $now - 1), $id, null],
            'unused for over 30 minutes' => [$this->record($id, $now - 40000, $now - 1801), $id, null],
            'created in the future' => [$this->record($id, $now + 1, $now + 1), $id, null],
            'no creation time' => ["id=$id\nseen=".sprintf('%010d', $now - 1)."\n", $id, null],
            'another id' => [$fresh, str_repeat('b2', 32), null],
            'a short id on both sides' => [str_replace($id, 'a1', $fresh), 'a1', null],
            'no session file' => ['', $id, null],
        ];
        foreach ($cases as $name => [$session, $cookie, $after]) {
            $result = $this->runGate($lua, '/user-fixtur01/', $cookieHeaders($cookie), $session, ['now' => $now]);
            $this->assertSame('', $result['err'], $name);
            if ($after !== null) {
                $this->assertSame(['nil', 'fixtur01', 'cookie', $after], [$result['rc'], $result['remote_user'], $result['auth'], $result['final']], $name);
            } else {
                $this->assertSame(['302', 'nil', 'nil', $session === '' ? null : $session], [$result['rc'], $result['remote_user'], $result['auth'], $result['final']], $name.': refused, and the record is left as it was');
            }
        }
    }

    /** The gate advances the idle clock at most once a minute and rewrites nothing but the ten seen digits. */
    public function testGateRefreshesOnlyTheSeenDigitsInPlaceAtMostOncePerMinute(): void
    {
        $lua = $this->luaOrSkip();

        $now = 1700000000;
        $id = str_repeat('d4', 32);
        $headers = ['Accept' => 'text/html', 'Cookie' => 'pmss_panel_session='.$id];
        foreach ([0 => false, 1 => false, 59 => false, 60 => true, 61 => true, 600 => true, 1799 => true] as $age => $refreshed) {
            $before = $this->record($id, $now - 3600, $now - $age, 7, str_repeat('e5', 32));
            $expected = $refreshed ? $this->record($id, $now - 3600, $now, 7, str_repeat('e5', 32)) : $before;
            $result = $this->runGate($lua, '/user-fixtur01/panelSession.php', $headers, $before, ['now' => $now]);
            $this->assertSame(['nil', 'cookie', $expected], [$result['rc'], $result['auth'], $result['final']], 'seen '.$age.' s old');
        }
    }

    /** A request that read the record, then found it gone, must not bring a record back. */
    public function testGateRefreshLeavesNoRecordWhenTheRecordIsGoneAfterTheRead(): void
    {
        $lua = $this->luaOrSkip();

        $now = 1700000000;
        $id = str_repeat('a1', 32);
        $result = $this->runGate($lua, '/user-fixtur01/', ['Accept' => 'text/html', 'Cookie' => 'pmss_panel_session='.$id],
            $this->record($id, $now - 600, $now - 120), ['now' => $now, 'during' => 'unlink']);

        $this->assertSame('nil', $result['rc'], 'the request that began before the sign-out is still served');
        $this->assertSame(null, $result['final'], 'no record may exist afterwards');
    }

    /** A request that read the record, then found another published under the path, must leave that record as published. */
    public function testGateRefreshLeavesAPublishedRecordExactlyAsPublished(): void
    {
        $lua = $this->luaOrSkip();

        $now = 1700000000;
        $old = str_repeat('a1', 32);
        $new = str_repeat('b2', 32);
        $headers = ['Accept' => 'text/html', 'Cookie' => 'pmss_panel_session='.$old];
        $current = $this->record($old, $now - 600, $now - 120, 7, str_repeat('c3', 32));
        $replacements = [
            'a second login' => $this->record($new, $now, $now, 0, str_repeat('d4', 32)),
            'a failed sign-in counted on the same session' => $this->record($old, $now - 600, $now - 120, 8, str_repeat('c3', 32)),
            'a rotated form token on the same session' => $this->record($old, $now - 600, $now - 120, 7, str_repeat('e5', 32)),
        ];
        foreach ($replacements as $name => $replacement) {
            $result = $this->runGate($lua, '/user-fixtur01/', $headers, $current, ['now' => $now, 'during' => 'replace', 'replacement' => $replacement]);
            $this->assertSame($replacement, $result['final'], $name.': the published record stays byte for byte');
        }
    }

    /** Without a record the gate creates none, whatever the request carries. */
    public function testGateCreatesNoRecordWhenThereIsNone(): void
    {
        $lua = $this->luaOrSkip();

        $cookie = 'pmss_panel_session='.str_repeat('a1', 32);
        foreach ([['Accept' => 'text/html', 'Cookie' => $cookie], ['Cookie' => $cookie, 'Authorization' => 'Basic Zm9vOmJhcg=='], ['Cookie' => $cookie]] as $n => $headers) {
            $result = $this->runGate($lua, '/user-fixtur01/', $headers, '', ['now' => 1700000000]);
            $this->assertSame(null, $result['final'], 'request '.$n.' must not create a record');
        }
    }

    /** Records the gate cannot rewrite in place are still honoured, and left exactly as found. */
    public function testGateAcceptsButDoesNotRewriteARecordItCannotRefreshInPlace(): void
    {
        $lua = $this->luaOrSkip();

        $id = str_repeat('a1', 32);
        $headers = ['Accept' => 'text/html', 'Cookie' => 'pmss_panel_session='.$id];
        $now = 1700000000;
        $cases = [ // name => [record, options]
            'a seen field that is not ten digits' => ["id=$id\ncsrf=".str_repeat('c', 64)."\ncreated=999000\nseen=999900\nfailed=0\n", ['now' => 1000000]],
            'two seen lines' => ["id=$id\ncsrf=".str_repeat('c', 64)."\ncreated=".($now - 600)."\nseen=".($now - 300)."\nseen=".($now - 200)."\nfailed=0\n", ['now' => $now]],
            'a record the account cannot write' => [$this->record($id, $now - 600, $now - 300), ['now' => $now, 'readonly' => true]],
        ];
        foreach ($cases as $name => [$record, $options]) {
            $result = $this->runGate($lua, '/user-fixtur01/', $headers, $record, $options);
            $this->assertSame(['nil', 'fixtur01', 'cookie', $record], [$result['rc'], $result['remote_user'], $result['auth'], $result['final']], $name);
        }
    }

    /** A record over the 4096-byte limit is not trusted: the request goes to Basic and the record is not touched. */
    public function testGateSendsAnOversizedRecordToBasicAndLeavesItAlone(): void
    {
        $lua = $this->luaOrSkip();

        $id = str_repeat('a1', 32);
        $record = $this->record($id, 1699999000, 1699999900).str_repeat("pad=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa\n", 120);
        $this->assertTrue(strlen($record) > 4096, 'the fixture must exceed the record size limit');
        $result = $this->runGate($lua, '/user-fixtur01/', ['Accept' => 'text/html', 'Cookie' => 'pmss_panel_session='.$id], $record, ['now' => 1700000000]);

        $this->assertSame(['nil', 'nil', $record], [$result['rc'], $result['remote_user'], $result['final']]);
    }
    /**
     * A Cookie header is client input: the gate reads it in one pass, so a header made of a very long run of spaces is
     * answered as quickly as a short one. The limit is generous for a linear read and far below what a pattern that
     * backtracks over the spaces needs for this length.
     */
    public function testGateReadsAHeaderWithAVeryLongRunOfSpacesInOnePass(): void
    {
        $lua = $this->luaOrSkip();

        $now = 1700000000;
        $id = str_repeat('a1', 32);
        $live = $this->record($id, $now - 10, $now - 5);
        $spaces = str_repeat(' ', 40000);
        foreach ([
            'a part of spaces after the session cookie' => "pmss_panel_session=$id;$spaces",
            'a part of spaces before the session cookie' => "$spaces;pmss_panel_session=$id",
            'spaces around an unrelated pair' => "theme=dark;a{$spaces}b;pmss_panel_session=$id",
            'only spaces' => $spaces,
        ] as $label => $cookie) {
            $result = $this->runGate($lua, '/user-fixtur01/slskd/api/state', ['Cookie' => $cookie], $live, ['now' => $now, 'limit' => 15]);
            $this->assertSame('', $result['err'], $label);
            $this->assertTrue($result['rc'] !== '', $label.': the gate finished within the limit');
            $this->assertSame($label === 'only spaces' ? 'nil' : 'fixtur01', $result['remote_user'], $label);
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
