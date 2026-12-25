<?php
namespace PMSS\Tests;

/** Private loopback transport for socket admission tests; never uses a host account. */
trait PikkumiesSocketLiveFixture
{
    private function binary(array $paths): ?string
    {
        foreach ($paths as $path) if (is_executable($path)) return $path;
        return null;
    }

    private function freePort(): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $this->assertTrue(is_resource($server), 'no loopback port: '.$error);
        $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
        fclose($server);
        return $port;
    }

    private function waitForPort(int $port, string $dir): void
    {
        for ($i = 0; $i < 50; ++$i) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);
            if (is_resource($socket)) { fclose($socket); return; }
            usleep(100000);
        }
        $this->fail('lighttpd did not listen: '.@file_get_contents($dir.'/stderr.log').@file_get_contents($dir.'/error.log'));
    }

    /** A real HTTP upgrade, with a stub backend that validates the WebSocket handshake. */
    private function upgrade(int $port, string $path, string $cookie = '', string $basic = ''): string
    {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 2);
        $this->assertTrue(is_resource($socket), 'connect failed: '.$error);
        try {
            stream_set_timeout($socket, 3);
            fwrite($socket, 'GET '.$path." HTTP/1.1\r\nHost: localhost\r\nConnection: Upgrade\r\nUpgrade: websocket\r\n"
                ."Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 13\r\n"
                .($cookie === '' ? '' : 'Cookie: '.$cookie."\r\n")
                .($basic === '' ? '' : 'Authorization: Basic '.base64_encode($basic)."\r\n")."\r\n");
            $headers = '';
            while (strlen($headers) < 8192 && ($line = fgets($socket, 4096)) !== false) {
                $headers .= $line;
                if ($line === "\r\n") break;
            }
            return $headers;
        } finally {
            fclose($socket);
        }
    }

    private function backendScript(string $dir): string
    {
        $script = <<<'PHP'
<?php
$dir = $argv[1];
$server = stream_socket_server('unix://'.$dir.'/ui.sock', $errno, $error);
if (!is_resource($server)) exit(1);
while ($client = @stream_socket_accept($server, 15)) {
    stream_set_timeout($client, 2);
    $request = '';
    while (strlen($request) < 8192 && ($line = fgets($client, 4096)) !== false) {
        $request .= $line;
        if ($line === "\r\n") break;
    }
    file_put_contents($dir.'/request', $request);
    $valid = preg_match('/^Connection:.*\bupgrade\b/im', $request)
        && preg_match('/^Upgrade:\s*websocket\s*$/im', $request)
        && preg_match('/^Sec-WebSocket-Key:\s*([^\r\n]+)/im', $request, $key);
    if ($valid) {
        $accept = base64_encode(sha1(trim($key[1]).'258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        fwrite($client, "HTTP/1.1 101 Switching Protocols\r\nConnection: Upgrade\r\nUpgrade: websocket\r\nSec-WebSocket-Accept: $accept\r\n\r\n");
    } else {
        fwrite($client, "HTTP/1.1 400 Bad Request\r\nContent-Length: 0\r\n\r\n");
    }
    fclose($client);
}
PHP;
        return $this->pmssWriteFile($dir.'/backend.php', $script);
    }

    /** Remap only the record read into the fixture; execute the unmodified shipped gate. */
    private function gateWrapper(string $dir): string
    {
        $script = 'local open = io.open'."\n"
            .'io.open = function(path, mode)'."\n"
            .' if path == "/home/fixtur01/.lighttpd/pikkumies-socket" then'."\n"
            .'  local fault = open("'.$dir.'/fault", "rb")'."\n"
            .'  if fault then fault:close(); error("injected record read fault") end'."\n"
            .'  path = "'.$dir.'/.lighttpd/pikkumies-socket"'."\n end\n return open(path, mode)\nend\n"
            // Keep the shipped body in magnet's request environment; dofile would use Lua's global environment.
            .'local function gate()'."\n".$this->pmssReadRepoFile('scripts/lib/lighttpd/pikkumiesSocketGate.lua')."\nend\n"
            .'local ok, rc = pcall(gate)'."\n"
            .'io.open = open'."\nif not ok then error(rc) end\nreturn rc\n";
        return $this->pmssWriteFile($dir.'/pikkumiesSocketGate.lua', $script);
    }
}
