<?php
/** Build a private loopback WebDAV server with the managed public symlink and policy. */
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/lighttpd/configRender.php';

trait WebdavPublicFixture
{
    private $webdavVersion;
    private $webdavBase;
    private $webdavCurl;
    private $webdavHome;
    private $webdavDir;

    /** Run only on the testing machine; every server and file belongs to this fixture. */
    private function withPublicWebdav(string $mode, callable $probe)
    {
        $servers = array_values(array_filter(['/usr/sbin/lighttpd', '/usr/local/sbin/lighttpd', '/usr/bin/lighttpd'], 'is_executable'));
        $clients = array_values(array_filter(['/usr/bin/curl', '/usr/local/bin/curl'], 'is_executable'));
        $this->webdavVersion = 'unavailable';
        if ($servers) {
            $version = $this->pmssExecShellCommand(escapeshellarg($servers[0]).' -v');
            if (preg_match('~lighttpd/(\d+\.\d+\.\d+)~', $version['output'], $match)) $this->webdavVersion = $match[1];
        }
        $modules = array_merge(glob('/usr/lib/lighttpd/mod_webdav.so') ?: [], glob('/usr/lib/*/lighttpd/mod_webdav.so') ?: []);
        if (!$servers || !$clients || !$modules || !is_file(dirname($modules[0]).'/mod_authn_file.so')
            || !function_exists('simplexml_load_string')) {
            throw new SkipTest('lighttpd '.$this->webdavVersion.': needs WebDAV/auth modules, curl and SimpleXML');
        }
        $this->webdavDir = $dir = $this->pmssMakeTempDir('pmss-webdav-public-', 0700);
        $this->webdavHome = $home = $dir.'/home';
        foreach (['.lighttpd/custom', '.local/share/pmss/public/file.txt', '.local/share/pmss/public/sub/child.txt',
            '.local/share/pmss/publicXYZ/target-only.txt', 'www/publicXYZ/source-only.txt', 'data/control.txt'] as $file) {
            $this->pmssWriteFile($home.'/'.$file, "fixture\n", 0700);
        }
        $this->assertTrue(symlink('../.local/share/pmss/public', $home.'/www/public'));
        // Fixture credentials are random, hashed on the server and private on both sides.
        $password = bin2hex(random_bytes(16));
        $this->pmssWriteFile($dir.'/htpasswd', 'fixtur01:'.password_hash($password, PASSWORD_BCRYPT)."\n");
        $this->pmssWriteFile($dir.'/curl.cfg', 'user = "fixtur01:'.$password.'"'."\n");
        $this->assertTrue(chmod($dir.'/htpasswd', 0600));
        $this->assertTrue(chmod($dir.'/curl.cfg', 0600));

        $template = $this->pmssReadRepoFile('etc/seedbox/config/template.lighttpd');
        $this->assertSame(1, preg_match('/^# PMSS_WEBDAV_BEGIN$(.*?)^# PMSS_WEBDAV_END$/ms', $template, $match));
        $policy = '';
        $this->pmssWithEnv(['PMSS_HOME_DIR' => $dir], static function () use (&$policy) {
            $policy = \pmssWebdavWwwPolicyBlock('fixtur01');
        });
        $block = str_replace('##PMSS_WEBDAV_WWW_POLICY##', $policy, $match[1]);
        // The baseline removes the new block; the fault removes only its method condition.
        if ($mode !== 'scoped') {
            $block = preg_replace('/^\$HTTP\["request-method"\] == "PROPFIND" \{\n(.*?)^\}\n?/ms',
                $mode === 'baseline' ? '' : '$1', $block, 1, $count);
            $this->assertSame(1, $count, 'Expected exactly one managed PROPFIND block');
        }
        $block = str_replace(['##username', '/home/fixtur01/'], ['fixtur01', $home.'/'], $block);
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $this->assertTrue(is_resource($socket), 'No loopback port: '.$error);
        try { $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1); }
        finally { fclose($socket); }
        $this->webdavBase = 'http://127.0.0.1:'.$port.'/webdav-fixtur01/';
        $this->webdavCurl = escapeshellarg($clients[0]).' -q -K '.escapeshellarg($dir.'/curl.cfg');
        $config = 'server.modules = ( "mod_access", "mod_auth", "mod_authn_file", "mod_alias", "mod_webdav" )'."\n"
            .'server.bind = "127.0.0.1"'."\n".'server.port = '.$port."\n"
            .'server.document-root = "'.$home.'/.local/share/pmss/public/"'."\n"
            .'server.errorlog = "'.$dir.'/error.log"'."\n"
            .'auth.backend = "htpasswd"'."\n".'auth.backend.htpasswd.userfile = "'.$dir.'/htpasswd"'."\n"
            .'auth.require = ( "/webdav-fixtur01/" => ( "method" => "basic", "realm" => "fixture", "require" => "user=fixtur01" ) )'."\n"
            .'alias.url = ( "/webdav-fixtur01/" => "'.$home.'/" )'."\n".$block;
        $this->pmssWriteFile($dir.'/lighttpd.conf', $config);
        $command = escapeshellarg($servers[0]).' -m '.escapeshellarg(dirname($modules[0])).' -f '.escapeshellarg($dir.'/lighttpd.conf');
        $check = $this->pmssExecShellCommand($command.' -tt');
        if (preg_match("/dlopen.*failed|(?:can't|cannot) load plugin|loading plugins finally failed/i", $check['output'])) {
            throw new SkipTest('lighttpd '.$this->webdavVersion.': missing fixture module: '.$check['output']);
        }
        $this->assertSame(0, $check['rc'], 'lighttpd '.$this->webdavVersion.': '.$check['output']);
        $process = proc_open('exec '.$command.' -D', [0 => ['file', '/dev/null', 'r'],
            1 => ['file', $dir.'/stdout.log', 'w'], 2 => ['file', $dir.'/stderr.log', 'w']], $pipes);
        $this->assertTrue(is_resource($process), 'Could not start fixture lighttpd');
        try {
            $ready = false;
            for ($i = 0; $i < 50; $i++) {
                $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);
                if (is_resource($socket)) { fclose($socket); $ready = true; break; }
                usleep(100000);
            }
            $this->assertTrue($ready, 'lighttpd '.$this->webdavVersion.' did not listen: '
                .substr((string) @file_get_contents($dir.'/stderr.log'), -800)
                .substr((string) @file_get_contents($dir.'/error.log'), -800));
            return $probe();
        } finally {
            proc_terminate($process);
            proc_close($process);
        }
    }

    /** Use XML Content-Type explicitly (#1104), bounded I/O and no inherited proxy. */
    private function publicRequest(string $method, string $path, int $depth = 0, string $destination = ''): array
    {
        $command = $this->webdavCurl.' --noproxy "*" --path-as-is --max-time 3 -sS -o '
            .escapeshellarg($this->webdavDir.'/body').' -w "%{http_code}" -X '.escapeshellarg($method);
        if ($method === 'PROPFIND') {
            $command .= ' -H '.escapeshellarg('Depth: '.$depth).' -H "Content-Type: application/xml" --data-binary '
                .escapeshellarg('<d:propfind xmlns:d="DAV:"><d:allprop/></d:propfind>');
        } elseif ($method === 'PUT') {
            $command .= ' --data-binary "replacement"';
        }
        if ($destination !== '') $command .= ' -H '.escapeshellarg('Destination: '.$this->webdavBase.$destination);
        $result = $this->pmssExecShellCommand($command.' '.escapeshellarg($this->webdavBase.$path));
        $this->assertSame(0, $result['rc'], $result['output']);
        return [trim($result['output']), (string) file_get_contents($this->webdavDir.'/body')];
    }

    /** Compare stable DAV properties, excluding per-fixture inode times and database sizes. */
    private function publicListing(string $path, int $depth): array
    {
        [$status, $body] = $this->publicRequest('PROPFIND', $path, $depth);
        $this->assertSame('207', $status, $path.' Depth '.$depth);
        $xml = simplexml_load_string($body);
        $this->assertTrue($xml !== false, 'Expected a DAV XML response');
        $xml->registerXPathNamespace('d', 'DAV:');
        $rows = [];
        foreach ($xml->xpath('//d:response') as $response) {
            $dav = $response->children('DAV:');
            $rows[rawurldecode((string) $dav->href)] = isset($dav->propstat->prop->resourcetype->collection);
        }
        ksort($rows);
        return $rows;
    }
}
