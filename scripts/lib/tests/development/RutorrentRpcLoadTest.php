<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
foreach (['pmssRpcXml.php', 'pmssRpcPolicy.php', 'pmssRpcLoad.php'] as $file) {
    require_once dirname(__DIR__, 4).'/etc/skel/www/rutorrent/php/'.$file;
}

class RutorrentRpcLoadTest extends TestCase
{
    public function testLiteralValuesAreRequotedWithoutLosingSpacedLabelsOrLaterArguments(): void
    {
        foreach ([
            ['d.custom1.set=TV Shows', 'd.custom1.set="TV Shows"'],
            ['d.custom1.set="TV Shows"', 'd.custom1.set="TV Shows"'],
            ['d.custom1.set=Bob"s `Show`', 'd.custom1.set="Bob\\"s `Show`"'],
            ['d.custom1.set="A\\"B\\\\C"', 'd.custom1.set="A\\"B\\\\C"'],
            ['d.custom1.set="one,two;three"', 'd.custom1.set="one,two;three"'],
            ['d.custom.set=category,TV Shows', 'd.custom.set="category","TV Shows"'],
            ['d.custom1.set=', 'd.custom1.set=""'],
            ['d.priority.set=2', 'd.priority.set="2"'],
            // rTorrent skips spaces before each value and after a quoted one.
            ['d.custom1.set= "TV Shows"', 'd.custom1.set="TV Shows"'],
            ['d.custom1.set="x" ', 'd.custom1.set="x"'],
            ['d.custom.set="a" , "b"', 'd.custom.set="a","b"'],
            ['d.custom.set= a, b', 'd.custom.set="a","b"'],
        ] as [$input, $expected]) {
            $this->assertSame($expected, \pmssRutorrentRpcLoadCommand($input, '/unused'));
            $params = [['string', ''], ['base64', 'ZDpl'], ['string', $input], ['string', 'd.priority.set=2']];
            $body = $this->loadBody($params);
            $prepared = \pmssRutorrentRpcTrustedBody($body, '/unused');
            $this->assertTrue(is_string($prepared));
            $xml = new \DOMDocument();
            $this->assertTrue($xml->loadXML($prepared));
            $values = $xml->getElementsByTagName('param');
            $this->assertSame(4, $values->length);
            $this->assertSame($expected, $values->item(2)->textContent);
            $this->assertSame('d.priority.set="2"', $values->item(3)->textContent);
        }
    }

    public function testSubstitutionsExecuteAndAmbiguousValuesRefuseTheEntireLoad(): void
    {
        foreach (['d.custom1.set=$execute.capture=id', 'd.custom1.set="cost $5"',
            'd.custom1.set=escaped\\$value', 'execute=id', 'execute.nothrow=id', 'execute2=id',
            'import=/tmp/rc', 'try_import=/tmp/rc', 'd.custom1.set=foo;execute=id',
            'd.custom1.set="unterminated', 'd.custom1.set="label"junk', 'd.custom1.set=trailing\\',
            'd.custom1.set=one,two', 'd.custom.set=only-one', 'd.unknown.set=value',
            "d.custom1.set=line\nbreak", "d.custom1.set=tab\tvalue", "d.custom1.set=nul\0value"] as $command) {
            $this->assertSame(null, \pmssRutorrentRpcLoadCommand($command, '/unused'), $command);
            // The already accepted label cannot authorize a later unsafe command.
            $params = [['string', ''], ['base64', 'ZDpl'], ['string', 'd.custom1.set=TV Shows'], ['string', $command]];
            $this->assertSame(null, \pmssRutorrentRpcTrustedBody($this->loadBody($params), '/unused'));
        }
    }

    public function testDirectoryStaysInsideHomeIncludingSymlinksAndMissingChildren(): void
    {
        $home = $this->pmssMakeTempDir('pmss-rpc-home-');
        $outside = $this->pmssMakeTempDir('pmss-rpc-outside-');
        $this->pmssEnsureDir($home.'/Downloads');
        $this->assertTrue(symlink($outside, $home.'/escape'));
        $this->assertTrue(symlink($home.'/Downloads', $home.'/inside'));
        $this->assertTrue(symlink($outside.'/missing', $home.'/dangling'));
        foreach ([$home, $home.'/Downloads', $home.'/Downloads/TV Shows', $home.'/inside/new', $home.'/Downloads/.hidden'] as $path) {
            $this->assertSame('d.directory.set="'.$path.'"', \pmssRutorrentRpcLoadCommand('d.directory.set='.$path, $home));
        }
        foreach ([$outside, $home.'-sibling/new', $home.'/../escape', $home.'/./Downloads',
            $home.'/escape/new', $home.'/dangling/new', $home.'/.ssh', $home.'/.ssh/new', $home.'/.config', 'relative', '~/Downloads', '/', ''] as $path) {
            $this->assertSame(null, \pmssRutorrentRpcLoadCommand('d.directory.set='.$path, $home), $path);
            $params = [['string', ''], ['base64', 'ZDpl'], ['string', 'd.directory.set='.$path]];
            $this->assertSame(null, \pmssRutorrentRpcTrustedBody($this->loadBody($params), $home));
        }
    }

    public function testMulticallRebuildsLoadValuesAndRejectsMixedUnsafeLoads(): void
    {
        $params = [['string', ''], ['base64', 'ZDpl'], ['string', 'd.custom1.set=TV Shows']];
        $call = ['struct', ['methodName' => ['string', 'load.raw_start'], 'params' => ['array', $params]]];
        $body = '<methodCall><methodName>system.multicall</methodName><params><param>'
            .\pmssRutorrentRpcValueXml(['array', [$call]]).'</param></params></methodCall>';
        $prepared = \pmssRutorrentRpcTrustedBody($body, '/unused');
        $this->assertTrue(is_string($prepared));
        $this->assertStringContainsString('d.custom1.set="TV Shows"', $prepared);
        $this->assertSame(null, \pmssRutorrentRpcTrustedBody(str_replace('TV Shows', '$execute=id', $body), '/unused'));
    }

    public function testLoadRequiresExplicitTargetSourceAndStringCommands(): void
    {
        foreach ([[], [['string', '']], [['string', 'hash'], ['base64', 'ZDpl']],
            [['string', ''], ['array', []]], [['string', ''], ['base64', 'ZDpl'], ['int', '2']]] as $params) {
            $this->assertSame(null, \pmssRutorrentRpcTrustedBody($this->loadBody($params), '/unused'));
        }
    }

    private function loadBody(array $params): string
    {
        return '<methodCall><methodName>load.raw_start</methodName><params>'
            .implode('', array_map(static function ($value) {
                return '<param>'.\pmssRutorrentRpcValueXml($value).'</param>';
            }, $params)).'</params></methodCall>';
    }
}
