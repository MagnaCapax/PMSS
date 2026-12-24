<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
foreach (['pmssRpcXml.php', 'pmssRpcPolicy.php', 'pmssRpcLoad.php'] as $file) {
    require_once dirname(__DIR__, 4).'/etc/skel/www/rutorrent/php/'.$file;
}

class RutorrentRpcPolicyTest extends TestCase
{
    public function testFixedGettersAndLoadFamilyAreAllowed(): void
    {
        foreach (['system.hostname', 'system.client_version', 'system.api_version', 'd.name', 'd.custom1',
            't.url', 'f.path', 'p.address', 'system.listMethods'] as $method) {
            $body = $this->call($method);
            $this->assertTrue(is_string(\pmssRutorrentRpcTrustedBody($body, '/unused')), $method);
        }
        foreach (['load.start', 'load.normal', 'load.raw_start', 'load.raw', 'load.verbose',
            'load.start_verbose', 'load.raw_verbose', 'load.raw_start_verbose'] as $method) {
            $params = '<param><value><string/></value></param><param><value><'
                .(strpos($method, 'load.raw') === 0 ? 'base64>ZDpl</base64>' : 'string>/tmp/a.torrent</string>')
                .'</value></param>';
            $this->assertTrue(is_string(\pmssRutorrentRpcTrustedBody($this->call($method, $params), '/unused')), $method);
        }
    }

    public function testExecuteFamiliesImportMutatorsAndUnknownMethodsAreRefused(): void
    {
        foreach (['execute', 'execute2', 'execute.nothrow', 'execute.capture', 'execute_lua', 'import',
            'try_import', 'd.erase', 'd.directory.set', 'd.custom1.set', 'system.method.set',
            'system.file.allocate.set', 'system.unknown', 'load.future', 'system.hostname ', 'SYSTEM.HOSTNAME'] as $method) {
            $this->assertSame(null, \pmssRutorrentRpcTrustedBody($this->call($method), '/unused'), $method);
        }
    }

    public function testEveryMulticallMemberMustBeAllowed(): void
    {
        $getter = ['struct', ['methodName' => ['string', 'system.hostname'], 'params' => ['array', []]]];
        foreach (['system.client_version', 'execute', 'import', 'system.multicall', 'd.erase'] as $method) {
            $other = ['struct', ['methodName' => ['string', $method], 'params' => ['array', []]]];
            foreach ([[$getter, $other], [$other, $getter]] as $calls) {
                $body = $this->call('system.multicall', '<param>'.\pmssRutorrentRpcValueXml(['array', $calls]).'</param>');
                $this->assertSame($method === 'system.client_version', is_string(\pmssRutorrentRpcTrustedBody($body, '/unused')));
            }
        }
        $paramsFirst = ['struct', ['params' => ['array', []], 'methodName' => ['string', 'system.hostname']]];
        $body = $this->call('system.multicall', '<param>'.\pmssRutorrentRpcValueXml(['array', [$paramsFirst]]).'</param>');
        $this->assertSame(null, \pmssRutorrentRpcTrustedBody($body, '/unused'));
    }

    public function testGetterMulticallsCannotSmuggleCommandsOrExpressions(): void
    {
        foreach (['d.name=' => true, 't.url=' => true, 'f.path=' => true, 'p.address=' => true,
            'execute=id' => false, 'd.name=;execute=id' => false, 'd.name=$execute=id' => false,
            'd.directory.set=/tmp' => false, 'system.unknown=' => false, 'd.name' => false] as $command => $allowed) {
            $params = '';
            foreach (['', 'main', $command] as $value) $params .= '<param>'.\pmssRutorrentRpcValueXml(['string', $value]).'</param>';
            $this->assertSame($allowed, is_string(\pmssRutorrentRpcTrustedBody($this->call('d.multicall2', $params), '/unused')), $command);
        }
    }

    /** Every wrapper family takes fixed getters only, and a base64 source is only for the raw loads. */
    public function testEveryWrapperFamilyAndTheLoadSourceKindAreChecked(): void
    {
        foreach (['d.multicall' => 'd.name=', 'd.multicall2' => 'd.name=', 't.multicall' => 't.url=',
            'f.multicall' => 'f.path=', 'p.multicall' => 'p.address='] as $wrapper => $getter) {
            foreach ([$getter => true, 'execute=id' => false, $getter.'x' => false, 'd.erase=' => false] as $command => $allowed) {
                $params = '';
                foreach (['', 'main', $command] as $value) $params .= '<param>'.\pmssRutorrentRpcValueXml(['string', $value]).'</param>';
                $this->assertSame($allowed, is_string(\pmssRutorrentRpcTrustedBody($this->call($wrapper, $params), '/unused')), $wrapper.' '.$command);
            }
        }
        $base64 = '<param><value><string/></value></param><param><value><base64>ZDpl</base64></value></param>';
        $this->assertSame(null, \pmssRutorrentRpcTrustedBody($this->call('load.start', $base64), '/unused'));
        $this->assertSame(null, \pmssRutorrentRpcTrustedBody($this->call('load.normal', $base64), '/unused'));
        $this->assertTrue(is_string(\pmssRutorrentRpcTrustedBody($this->call('load.raw_start', $base64), '/unused')));
    }

    public function testMalformedXmlAndAmbiguousTypesStayUntrusted(): void
    {
        $valid = $this->call('system.hostname');
        foreach (['', '<methodCall>', $valid.$valid, '<!DOCTYPE methodCall SYSTEM "file:///missing">'.$valid,
            '<!DOCTYPE methodCall [<!ENTITY e "system.hostname">]>'.str_replace('system.hostname', '&e;', $valid),
            str_replace('<methodCall>', '<methodCall xmlns="urn:rpc">', $valid),
            str_replace('<methodCall>', '<methodCall extra="1">', $valid),
            str_replace('</methodName>', '<string>extra</string></methodName>', $valid),
            str_replace('<params>', '<params>extra', $valid),
            str_replace('<params>', '<methodName>execute</methodName><params>', $valid),
            str_replace('<params>', '<params><param><value><boolean>1</boolean></value></param>', $valid),
            str_replace('<params>', '<params><param><value><string>x</string><string>y</string></value></param>', $valid),
            str_replace('<params>', '<params><param><value><array><data/></array></value></param>', $valid),
            str_replace('<params>', '<params><param><value><i4>1x</i4></value></param>', $valid),
            str_replace('<params>', '<params><!-- hidden -->', $valid), $valid."\0"] as $body) {
            $this->assertSame(null, \pmssRutorrentRpcTrustedBody($body, '/unused'));
        }
    }

    public function testDuplicateMulticallMembersAndExcessiveNestingAreRefused(): void
    {
        $members = '<member><name>methodName</name><value>system.hostname</value></member>'
            .'<member><name>methodName</name><value>execute</value></member>'
            .'<member><name>params</name><value><array><data/></array></value></member>';
        $params = '<param><value><array><data><value><struct>'.$members
            .'</struct></value></data></array></value></param>';
        $this->assertSame(null, \pmssRutorrentRpcTrustedBody($this->call('system.multicall', $params), '/unused'));
        $nested = '<value>text</value>';
        for ($depth = 0; $depth < 14; ++$depth) $nested = '<value><array><data>'.$nested.'</data></array></value>';
        $this->assertSame(null, \pmssRutorrentRpcTrustedBody($this->call('system.multicall', '<param>'.$nested.'</param>'), '/unused'));
        // Valid scalar encodings are reconstructed, including implicit strings and escaped data.
        foreach (['<value/>', '<value>hash&amp;value</value>', '<value><i4>1</i4></value>',
            '<value><i8>2147483648</i8></value>', '<value><![CDATA[hash<value]]></value>'] as $value) {
            $this->assertTrue(is_string(\pmssRutorrentRpcTrustedBody($this->call('d.name', '<param>'.$value.'</param>'), '/unused')));
        }
    }

    private function call(string $method, string $params = ''): string
    {
        return '<methodCall><methodName>'.$method.'</methodName><params>'.$params.'</params></methodCall>';
    }
}
