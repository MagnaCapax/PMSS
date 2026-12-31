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
     * The request headers are lighty.r.req_header as lighttpd 1.4.60 and later model it: one table that reads and writes,
     * names matched without regard to case, and an empty or nil value removes the header; lighty.request is the same
     * table. $options legacy gives lighttpd 1.4.59 and older instead: no lighty.r, and a lighty.request that only reads.
     *
     * @param array<string,string> $headers
     * @param string $session content of fixtur01's session record; '' = no record
     * @param array{now?:int,during?:string,replacement?:string,readonly?:bool,legacy?:bool,status?:bool,runs?:int,method?:string,unreadable?:bool} $options status: the server offers lighty.status counters; runs: requests served by the same process; during: 'unlink' (the record is
     *        signed out) or 'replace' (another request publishes $replacement under the same path)
     * @return array{rc:string,remote_user:string,auth:string,location:string,challenge:string,final:?string,err:string,cookie:?string,header_writes:int}
     *         cookie is the Cookie header as the app behind the panel would get it after the gate (null: none left)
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
        $driver = "local notices = 0\n"
            ."print = function(text) if tostring(text):find(\"cookie header update unavailable\", 1, true) then notices = notices + 1 end end\n"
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
            .(!empty($options['unreadable']) ? "  if true then return nil, \"denied\" end\n" : '')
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
            ."local store, writes = {\n".$requestLines."}, 0\n"
            ."local function storedName(key)\n"
            ."  for name in pairs(store) do if name:lower() == key:lower() then return name end end\n"
            ."end\n"
            ."local reqHeader = setmetatable({}, {\n"
            ."  __index = function(_, key) local name = storedName(key) return name and store[name] or nil end,\n"
            ."  __newindex = function(_, key, value)\n"
            ."    writes = writes + 1\n"
            ."    local name = storedName(key) or key\n"
            ."    if value == nil or value == \"\" then store[name] = nil else store[name] = value end\n"
            ."  end,\n"
            ."})\n"
            ."local legacy = ".(!empty($options['legacy']) ? 'true' : 'false')."\n"
            ."lighty = {\n"
            ."  req_env = reqEnv,\n"
            ."  request = legacy and store or reqHeader,\n"
            ."  r = (not legacy) and { req_header = reqHeader, req_env = reqEnv } or nil,\n"
            ."  env = { [\"uri.path\"] = ".$this->luaQuote($path).", [\"request.method\"] = ".$this->luaQuote($options['method'] ?? 'GET')." },\n"
            ."  header = {},\n"
            ."}\n"
            .(!empty($options['status']) ? "lighty.status = {}\n" : '')
            .(!empty($options['unreadable']) ? "lighty.stat = function() return {} end\n" : '')
            // One request is two runs of the same file when the first lets it go on: the raw-url hook decides, the physical-path hook
            // then takes the cookie pair out. The request environment is fresh for every request; the process (and lighty.status) is not.
            ."local ok, rc\n"
            ."for _ = 1, ".max(1, (int) ($options['runs'] ?? 1))." do\n"
            ."  for key in pairs(reqEnv) do reqEnv[key] = nil end\n"
            ."  ok, rc = pcall(dofile, ".$this->luaQuote($gate).")\n"
            ."  if ok and rc == nil and reqEnv[\"PMSS_PANEL_STRIP\"] == \"1\" then\n"
            ."    local ok2, rc2 = pcall(dofile, ".$this->luaQuote($gate).")\n"
            ."    if not ok2 then ok, rc = ok2, rc2 end\n"
            ."  end\n"
            ."end\n"
            ."if not ok then io.write(\"ERR=\"..tostring(rc)..\"\\n\") os.exit(0) end\n"
            ."io.write(\"RC=\"..tostring(rc)..\"\\n\")\n"
            ."io.write(\"REMOTE_USER=\"..tostring(reqEnv[\"REMOTE_USER\"])..\"\\n\")\n"
            ."io.write(\"AUTH=\"..tostring(reqEnv[\"PMSS_PANEL_AUTH\"])..\"\\n\")\n"
            ."io.write(\"LOCATION=\"..tostring(lighty.header[\"Location\"])..\"\\n\")\n"
            ."io.write(\"CHALLENGE=\"..tostring(lighty.header[\"WWW-Authenticate\"])..\"\\n\")\n"
            // The Cookie header the app behind the panel would receive, hex-encoded, and how often the gate wrote a header.
            ."local cookieName = storedName(\"Cookie\")\n"
            ."io.write(\"COOKIE=\"..(cookieName and (store[cookieName]:gsub(\".\", function(c) return string.format(\"%02x\", c:byte()) end)) or \"ABSENT\")..\"\\n\")\n"
            ."io.write(\"WRITES=\"..writes..\"\\n\")\n"
            ."io.write(\"NOTICES=\"..notices..\"\\n\")\n"
            // The record's bytes at the end, hex-encoded so its newlines survive the line protocol.
            ."local final = files[RECORD]\n"
            ."io.write(\"FINAL=\"..(final and (final.content:gsub(\".\", function(c) return string.format(\"%02x\", c:byte()) end)) or \"ABSENT\")..\"\\n\")\n";

        $dir = $this->pmssMakeTempDir('panelgate');
        $driverPath = $dir.'/driver.lua';
        file_put_contents($driverPath, $driver);

        // options['limit'] bounds the run in seconds: a gate that does not finish leaves no output, so its result stays empty.
        $limit = !empty($options['limit']) ? 'timeout '.(int) $options['limit'].' ' : '';
        $output = (string) @shell_exec($limit.$luaBinary.' '.escapeshellarg($driverPath).' 2>&1');
        $result = ['rc' => '', 'remote_user' => '', 'auth' => '', 'location' => '', 'challenge' => '', 'final' => null, 'err' => '', 'cookie' => null, 'header_writes' => 0, 'notices' => 0];
        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            if (strpos($line, 'RC=') === 0) {
                $result['rc'] = substr($line, 3);
            } elseif (strpos($line, 'REMOTE_USER=') === 0) {
                $result['remote_user'] = substr($line, 12);
            } elseif (strpos($line, 'AUTH=') === 0) {
                $result['auth'] = substr($line, 5);
            } elseif (strpos($line, 'LOCATION=') === 0) {
                $result['location'] = substr($line, 9);
            } elseif (strpos($line, 'CHALLENGE=') === 0) {
                $result['challenge'] = substr($line, 10);
            } elseif (strpos($line, 'FINAL=') === 0 && substr($line, 6) !== 'ABSENT') {
                $result['final'] = (string) hex2bin(substr($line, 6));
            } elseif (strpos($line, 'COOKIE=') === 0 && substr($line, 7) !== 'ABSENT') {
                $result['cookie'] = (string) hex2bin(substr($line, 7));
            } elseif (strpos($line, 'WRITES=') === 0) {
                $result['header_writes'] = (int) substr($line, 7);
            } elseif (strpos($line, 'NOTICES=') === 0) {
                $result['notices'] = (int) substr($line, 8);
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

    /** Dead-session app requests refuse tokens before redirecting HTML, while live sessions and API Basic still work. */
    public function testBearerAppSessionRecoveryRequestTable(): void
    {
        $lua = $this->luaOrSkip();
        $id = str_repeat('a1', 32);
        $now = 1700000000;
        $stale = $this->record($id, $now - 7200, $now - 3600);
        $cookie = ['Cookie' => 'pmss_panel_session='.$id];
        foreach (['slskd', 'scryer', 'openclaw'] as $app) {
            foreach ([['GET', 'Basic fixture', 'text/html', '302'], ['HEAD', 'Basic fixture', 'TEXT/HTML', '302'],
                ['GET', '', 'text/html', '302'], ['GET', 'Bearer fixture', '', '401'],
                ['GET', 'Bearer fixture', 'text/html', '401'], ['POST', 'Bearer fixture', '', '401'],
                ['POST', 'Basic fixture', 'text/html', 'nil'], ['GET', 'Basic fixture', 'application/json', 'nil'],
                ['GET', 'bearer fixture', '', 'nil'], ['GET', 'Negotiate fixture', '', 'nil']] as [$method, $auth, $accept, $rc]) {
                foreach (['', '/'] as $suffix) {
                    $path = '/user-fixtur01/'.$app.$suffix;
                    $headers = $cookie + ['Authorization' => $auth, 'Accept' => $accept];
                    $result = $this->runGate($lua, $path, $headers, $stale, ['now' => $now, 'method' => $method]);
                    $this->assertSame(['', $rc, 'nil', $rc === '401' ? 'Bearer' : 'nil'],
                        [$result['err'], $result['rc'], $result['remote_user'], $result['challenge']], "$app $method $auth $accept");
                    if ($rc === '302') $this->assertSame('/user-fixtur01/panelSessionLogin.php?return='.$path, $result['location']);
                    $live = $this->runGate($lua, $path, $headers, $this->record($id, $now - 10, $now - 5), ['now' => $now, 'method' => $method]);
                    $this->assertSame(['nil', 'fixtur01', 'cookie'], [$live['rc'], $live['remote_user'], $live['auth']]);
                }
            }
        }
        // A query is never copied into the recovery URL; path bytes are escaped once.
        $path = '/user-fixtur01/scryer/login with space?redirect=private';
        $result = $this->runGate($lua, $path, ['Authorization' => 'Basic fixture', 'Accept' => 'text/html']);
        $this->assertSame('/user-fixtur01/panelSessionLogin.php?return=/user-fixtur01/scryer/login%20with%20space', $result['location']);
        // Both existing read-error exits keep delegating, even for an app token accepting HTML.
        foreach ([['unreadable' => true], []] as $options) {
            $result = $this->runGate($lua, '/user-fixtur01/slskd/', $cookie + ['Authorization' => 'Bearer fixture', 'Accept' => 'text/html'],
                str_repeat('x', 4097), $options);
            $this->assertSame(['nil', 'nil', 'nil'], [$result['rc'], $result['remote_user'], $result['challenge']]);
        }
    }

    /** Discover Bearer clients from catalog data and installer refusals, then exercise the gate for each exact segment. */
    public function testRecoveryAppListMatchesCatalogAndInstallerClients(): void
    {
        require_once $this->pmssRepoPath('scripts/lib/toggleAppCatalog.php');
        $catalog = \pmssToggleAppCatalogRead();
        $apps = array_keys(array_filter($catalog, static function (array $row): bool { return !empty($row['bearerAuthorization']); }));
        foreach (glob($this->pmssRepoPath('etc/skel/bin/install-*')) ?: [] as $installer) {
            if (strpos((string) file_get_contents($installer), 'pmss_panel_session=') !== false) $apps[] = substr(basename($installer), 8);
        }
        $lua = $this->luaOrSkip();
        foreach (array_unique(array_merge($apps, array_keys($catalog), ['slskd.php', 'slskd-extra', 'Slskd', 'nested/slskd', ''])) as $app) {
            $result = $this->runGate($lua, '/user-fixtur01/'.$app, ['Accept' => 'text/html', 'Authorization' => 'Basic fixture']);
            $this->assertSame(in_array($app, $apps, true) ? '302' : 'nil', $result['rc'], $app);
            $this->assertSame('nil', $result['remote_user'], $app.': recovery never authenticates');
        }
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
        $result = $this->runGate($lua, '/user-fixtur01/panelSessionLogin.php', []);
        $this->assertSame('', $result['err'], 'gate raised a Lua error: '.$result['err']);
        $this->assertSame('fixtur01', $result['remote_user'], 'login handler must resolve the panel user');
        $this->assertSame('login', $result['auth']);
    }

    public function testGateRedirectsHtmlVisitorWithoutSessionToLogin(): void
    {
        $lua = $this->luaBinary();
        if ($lua === null) {
            $this->fail('no Lua interpreter (lua5.4/lua5.3/lua5.1/lua/luajit) available; CI and the dev container install lua5.4');
        }

        // No cookie, no Authorization, Accept: text/html -> redirect to login (302).
        $result = $this->runGate($lua, '/user-fixtur01/', ['Accept' => 'text/html']);
        $this->assertSame('302', $result['rc'], 'html visitor with no session must be redirected to login');
        $this->assertSame('/user-fixtur01/panelSessionLogin.php?return=/user-fixtur01/', $result['location']);

        // The bare "/user-fixtur01" form (no trailing slash) must match too — this is the
        // end-of-string case the original "$" anchor was meant to cover.
        $result = $this->runGate($lua, '/user-fixtur01', ['Accept' => 'text/html']);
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
     * An app behind the panel never gets the panel's session cookie, whatever the verdict on the session: the pair is taken out
     * of the Cookie header in the second run of the gate, and every other cookie stays in the order the browser sent it. The
     * route conditions on the Cookie header (the app routes' sign-in redirect and Bearer refusal) are evaluated between the two
     * runs, so they still see the pair (PanelLoginAppRoutesLiveTest).
     */
    public function testGateNeverForwardsTheSessionCookie(): void
    {
        $lua = $this->luaOrSkip();

        $now = 1700000000;
        $id = str_repeat('a1', 32);
        $other = str_repeat('b2', 32);
        $live = $this->record($id, $now - 10, $now - 5);
        // name => [Cookie header the browser sent, what the app receives (null: no Cookie header at all)]
        $cases = [
            'in the middle' => ["theme=dark; pmss_panel_session=$id; lang=fi", 'theme=dark; lang=fi'],
            'first' => ["pmss_panel_session=$id; theme=dark; lang=fi", 'theme=dark; lang=fi'],
            'last' => ["theme=dark; lang=fi; pmss_panel_session=$id", 'theme=dark; lang=fi'],
            'only' => ["pmss_panel_session=$id", null],
            'no space after the semicolon' => ["theme=dark;pmss_panel_session=$id;lang=fi", 'theme=dark; lang=fi'],
            'sent twice' => ["pmss_panel_session=$id; theme=dark; pmss_panel_session=$other", 'theme=dark'],
            'cookies of other names that share its letters stay' => ["pmss_panel_session_old=1; xpmss_panel_session=2; PMSS_PANEL_SESSION=3; pmss_panel_session=$id; pmss_panel=4",
                'pmss_panel_session_old=1; xpmss_panel_session=2; PMSS_PANEL_SESSION=3; pmss_panel=4'],
            'a value with an equals sign stays' => ["token=a=b==; pmss_panel_session=$id", 'token=a=b=='],
        ];
        foreach ($cases as $name => [$sent, $received]) {
            $result = $this->runGate($lua, '/user-fixtur01/slskd/api/state', ['Cookie' => $sent], $live, ['now' => $now]);
            $this->assertSame('', $result['err'], $name);
            $this->assertSame(['nil', 'fixtur01', 'cookie', $received], [$result['rc'], $result['remote_user'], $result['auth'], $result['cookie']],
                $name.': the session is accepted and the app gets no session cookie');
            $this->assertTrue(strpos((string) $result['cookie'], $id) === false && strpos((string) $result['cookie'], $other) === false, $name.': no session value left');
        }

        // A cookie the gate does not accept (another id, expired, no record, not a session id at all) is not passed on either.
        $refused = [
            'another id' => [$live, $other],
            'expired' => [$this->record($id, $now - 40000, $now - 5000), $id],
            'no record' => ['', $id],
            'not a session id' => [$live, 'deleted'],
        ];
        foreach ($refused as $name => [$session, $value]) {
            foreach ([[], ['Authorization' => 'Basic Zm9vOmJhcg=='], ['Accept' => 'text/html']] as $extra) {
                $result = $this->runGate($lua, '/user-fixtur01/slskd/api/state', ['Cookie' => "theme=dark; pmss_panel_session=$value"] + $extra, $session, ['now' => $now]);
                $this->assertSame('nil', $result['remote_user'], $name.': no session');
                // A request the gate answers itself (a redirect, a refusal) never goes on to an app; one that goes on carries no session cookie.
                if ($result['rc'] === 'nil') {
                    $this->assertSame('theme=dark', $result['cookie'], $name.' '.json_encode(array_keys($extra)).': the app gets no session cookie');
                }
            }
        }
        // The gate does not recognise a name with spaces around it as the panel's cookie, but the app must not get its value either.
        $result = $this->runGate($lua, '/user-fixtur01/slskd/', ['Cookie' => "theme=dark;  pmss_panel_session =$id ; lang=fi"], $live, ['now' => $now]);
        $this->assertSame('theme=dark; lang=fi', $result['cookie']);

        // The panel's own two pages read the cookie, so they get it as sent.
        foreach (['panelSessionLogin.php', 'panelSessionLogout.php'] as $page) {
            $result = $this->runGate($lua, '/user-fixtur01/'.$page, ['Cookie' => "theme=dark; pmss_panel_session=$id"], $live, ['now' => $now]);
            $this->assertSame(["theme=dark; pmss_panel_session=$id", 0], [$result['cookie'], $result['header_writes']], $page);
        }
    }

    /** A request without the panel's cookie, or off the panel's path, is passed on exactly as it came: no header is written. */
    public function testGateLeavesTheCookieHeaderAloneWhenThereIsNoPanelCookie(): void
    {
        $lua = $this->luaOrSkip();

        $id = str_repeat('a1', 32);
        $record = $this->record($id, 1699999990, 1699999995);
        foreach (['theme=dark;lang=fi ;  x=1', 'pmss_panel_session_old=1; xpmss_panel_session=2'] as $header) {
            foreach (['/user-fixtur01/slskd/', '/user-fixtur01/', '/webdav-fixtur01/file', '/user-Bad/'] as $path) {
                $result = $this->runGate($lua, $path, ['Cookie' => $header], $record, ['now' => 1700000000]);
                $this->assertSame([$header, 0], [$result['cookie'], $result['header_writes']], $path.' '.$header);
            }
        }
        $result = $this->runGate($lua, '/user-fixtur01/slskd/', ['Accept' => 'text/html'], '', ['now' => 1700000000]);
        $this->assertSame([null, 0], [$result['cookie'], $result['header_writes']], 'no Cookie header stays none');

        // Off the panel's path the gate does nothing at all, even when the panel's cookie is there.
        $result = $this->runGate($lua, '/webdav-fixtur01/file', ['Cookie' => "pmss_panel_session=$id"], '', ['now' => 1700000000]);
        $this->assertSame(["pmss_panel_session=$id", 0], [$result['cookie'], $result['header_writes']]);
    }

    /**
     * lighttpd before 1.4.60 cannot change a request header from a script. There the gate works as it always did, the
     * cookie stays in the request, and the log says so once per server process (never once per request).
     */
    public function testGateWithoutAWritableHeaderWorksAsBeforeAndSaysSoOncePerProcess(): void
    {
        $lua = $this->luaOrSkip();

        $now = 1700000000;
        $id = str_repeat('a1', 32);
        $live = $this->record($id, $now - 10, $now - 5);
        $sent = "theme=dark; pmss_panel_session=$id";
        $result = $this->runGate($lua, '/user-fixtur01/slskd/api/state', ['Cookie' => $sent], $live, ['now' => $now, 'legacy' => true, 'status' => true, 'runs' => 3]);
        $this->assertSame('', $result['err']);
        $this->assertSame(['nil', 'fixtur01', 'cookie', $sent, 0, 1], [$result['rc'], $result['remote_user'], $result['auth'], $result['cookie'], $result['header_writes'], $result['notices']],
            'the session is accepted, the request is unchanged, one notice for three requests');
        // Without status counters there is no memory across requests, so the gate stays quiet instead of logging every request.
        $result = $this->runGate($lua, '/user-fixtur01/slskd/api/state', ['Cookie' => $sent], $live, ['now' => $now, 'legacy' => true, 'runs' => 3]);
        $this->assertSame(['nil', $sent, 0], [$result['rc'], $result['cookie'], $result['notices']]);
        // No cookie in the request, nothing to say.
        $result = $this->runGate($lua, '/user-fixtur01/slskd/api/state', ['Authorization' => 'Basic Zm9vOmJhcg=='], '', ['now' => $now, 'legacy' => true, 'status' => true]);
        $this->assertSame(0, $result['notices']);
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
        $result = $this->runGate($lua, '/user-fixtur01/', ['Authorization' => 'Basic Zm9vOmJhcg==']);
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
        $result = $this->runGate($lua, '/webdav-fixtur01/file', ['Accept' => 'text/html']);
        $this->assertSame('nil', $result['rc']);
        $this->assertSame('nil', $result['remote_user'], 'non-panel paths must not set REMOTE_USER');

        foreach (['/user-', '/user-Fixtur01/'] as $path) {
            $result = $this->runGate($lua, $path, ['Accept' => 'text/html']);
            $this->assertSame('nil', $result['rc'], 'invalid panel user must delegate: '.$path);
            $this->assertSame('nil', $result['remote_user'], 'invalid panel user must not set REMOTE_USER: '.$path);
        }
    }
}
