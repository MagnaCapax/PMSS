<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/** Execute the shipped Lua; only its lighty, file and clock boundaries are stubbed. */
final class PikkumiesSocketGateExecutionTest extends TestCase
{
    private function quote(string $value): string
    {
        return '"'.str_replace(['\\', '"', "\n", "\r"], ['\\\\', '\\"', '\\n', '\\r'], $value).'"';
    }

    private function runGate(string $path, ?string $cookie, ?string $record, string $fault = '', bool $modern = false): array
    {
        $lua = '';
        foreach (['lua5.4', 'lua5.3', 'lua5.1', 'lua', 'luajit'] as $candidate) {
            if (trim((string) shell_exec('command -v '.escapeshellarg($candidate).' 2>/dev/null')) !== '') {
                $lua = $candidate;
                break;
            }
        }
        if ($lua === '') {
            // As PanelSessionGateExecutionTest's refresh cases: the PHP 8 sandbox VM has no Lua; CI installs lua5.4 and the PHP 7 sandbox runs these.
            throw new SkipTest('no Lua interpreter (lua5.4/lua5.3/lua5.1/lua/luajit) available');
        }
        $driver = 'local record = '.($record === null ? 'nil' : $this->quote($record))."\n"
            .'local fault = '.$this->quote($fault)."\n"
            ."os.time = function() return 1000000 end\n"
            ."io.open = function(path, mode)\n"
            ."  assert(mode == 'rb')\n"
            ."  if path ~= '/home/fixtur01/.lighttpd/pikkumies-socket' then return nil end\n"
            ."  if record == nil or fault == 'unreadable' then return nil end\n"
            ."  return {read = function(_, size) if fault == 'read' then error('read fault') end return record:sub(1, size) end, close = function() end}\n"
            ."end\n"
            .'local request = {'.($cookie === null ? '' : '["Cookie"] = '.$this->quote($cookie))."}\n"
            .'local attr = {["uri.path"] = '.$this->quote($path)."}\n"
            ."local reqenv = {}\n"
            // Debian 11's lighttpd 1.4.59 exposes no lighty.c table.
            ."lighty = {}\n"
            ."if fault == 'compare' then string.byte = function() error('compare fault') end end\n"
            .($modern ? 'lighty.r = {req_attr = attr, req_header = request, req_env = reqenv}'
                : 'lighty.env = attr; lighty.request = request; lighty.req_env = reqenv')."\n"
            .'local ok, rc = pcall(dofile, '.$this->quote($this->pmssRepoPath('scripts/lib/lighttpd/pikkumiesSocketGate.lua')).")\n"
            .'io.write(tostring(ok).."\n"..tostring(rc).."\n"..tostring(reqenv.REMOTE_USER).."\n"..tostring(request.Cookie))';
        $file = $this->pmssWriteFile($this->pmssMakeTempDir('pmss-socket-lua-').'/driver.lua', $driver);
        return explode("\n", trim((string) shell_exec(escapeshellarg($lua).' '.escapeshellarg($file).' 2>&1')));
    }

    public function testValidCookieSetsOnlyRemoteUserAndIsRemovedBeforeForwarding(): void
    {
        $id = str_repeat('a1', 32);
        $record = $id."=999999\n";
        foreach ([false, true] as $modern) {
            $this->assertSame(['true', 'nil', 'fixtur01', 'other=1; backend=2'],
                $this->runGate('/user-fixtur01/pikkumies/ws', 'other=1; pmss_pikkumies_socket='.$id.'; backend=2', $record, '', $modern));
            $this->assertSame(['true', 'nil', 'fixtur01', 'nil'],
                $this->runGate('/user-fixtur01/pikkumies/ws', 'pmss_pikkumies_socket='.$id, $record, '', $modern));
        }
    }

    public function testInvalidRecordsCookiesAndFaultsLeaveBasicAuthInCharge(): void
    {
        $id = str_repeat('a1', 32);
        $cookie = 'pmss_pikkumies_socket='.$id;
        $cases = [
            'empty cookie' => ['pmss_pikkumies_socket=', $id."=999999\n", ''],
            'missing record' => [$cookie, null, ''],
            'empty record' => [$cookie, '', ''],
            'unreadable record' => [$cookie, $id."=999999\n", 'unreadable'],
            'oversized record' => [$cookie, $id."=999999\n".str_repeat('x', 1024), ''],
            'wrong id' => [$cookie, str_repeat('b', 64)."=999999\n", ''],
            'expired' => [$cookie, $id.'='.(1000000 - 28800)."\n", ''],
            'future' => [$cookie, $id."=1000001\n", ''],
            'duplicate' => [$cookie.'; '.$cookie, $id."=999999\n", ''],
            'compare fault' => [$cookie, $id."=999999\n", 'compare'],
            'read fault' => [$cookie, $id."=999999\n", 'read'],
        ];
        foreach ($cases as $label => [$header, $record, $fault]) {
            foreach ([false, true] as $modern) {
                $this->assertSame(['true', 'nil', 'nil', 'other=1'],
                    $this->runGate('/user-fixtur01/pikkumies/ws', 'other=1; '.$header, $record, $fault, $modern), $label);
            }
        }
        $this->assertSame(['true', 'nil', 'nil', 'nil'], $this->runGate('/user-fixtur01/pikkumies/ws', null, $id."=999999\n"));
    }

    public function testRecordDifferingOnlyInTheLastCharacterCannotAuthenticate(): void
    {
        $id = str_repeat('a1', 32);
        $record = substr($id, 0, 63)."2=999999\n";
        foreach ([false, true] as $modern) {
            $this->assertSame(['true', 'nil', 'nil', 'nil'],
                $this->runGate('/user-fixtur01/pikkumies/ws', 'pmss_pikkumies_socket='.$id, $record, '', $modern));
        }
    }

    public function testShorterAndLongerCookiesCannotAuthenticate(): void
    {
        $id = str_repeat('a1', 32);
        foreach ([substr($id, 0, 63), $id.'2'] as $presented) {
            foreach ([false, true] as $modern) {
                $this->assertSame(['true', 'nil', 'nil', 'nil'],
                    $this->runGate('/user-fixtur01/pikkumies/ws', 'pmss_pikkumies_socket='.$presented, $id."=999999\n", '', $modern));
            }
        }
    }

    public function testSocketCredentialCannotAuthenticateNeighbouringPathsOrAccounts(): void
    {
        $cookie = 'pmss_pikkumies_socket='.str_repeat('a1', 32);
        $record = str_repeat('a1', 32)."=999999\n";
        foreach (['/user-fixtur01/', '/user-fixtur01/pikkumies/api/auth', '/user-fixtur01/pikkumies/ws/x',
            '/user-fixtur01/pikkumies/ws/', '/webdav-fixtur01/', '/user-fixtur02/pikkumies/ws'] as $path) {
            $forwarded = $path === '/user-fixtur02/pikkumies/ws' ? 'nil' : $cookie;
            $this->assertSame(['true', 'nil', 'nil', $forwarded], $this->runGate($path, $cookie, $record), $path);
        }
    }
}
