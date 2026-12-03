<?php
/** Lock legacy rTorrent rebuild commands, pins, output and phase ordering. */
namespace PMSS\Tests;

require_once __DIR__.'/RtorrentInstallerFixtureTest.php';

class RtorrentInstallerFlowCharacterizationTest extends TestCase
{
    use RtorrentInstallerFixture;

    public function testMatchedBuildSkipsAllMutationForBothTargetFamilies(): void
    {
        foreach ([[9, '0.9.6'], [10, '0.9.8-udns'], [12, '0.9.8-udns'], [0, '0.9.8-udns'], [-1, '0.9.8-udns']] as [$major, $version]) {
            $result = $this->fixture(['major' => $major, 'version' => 'rTorrent version '.$version.'.']);
            $this->assertSame([['version', 'rtorrent -h'], ['distro'], ['read', '/etc/debian_version']], $result['events']);
            $this->assertSame('', $result['output']);
            $this->assertSame(null, $result['error']);
            $this->assertSame(1, $result['returned']);
        }
    }

    public function testSuccessfulRebuildLocksBothArchiveFamiliesAndDependencyOrder(): void
    {
        foreach ([
            [12, '8-udns', '58a5d96c97c858736cf6dab2eec606c080bd23c0ab22864aecaac6d59233eefb', 'eac93f60a9dd5cd0b010b3f4c6f3b08878c050feb4d57fb847c584c94cea4708'],
            [9, '6', '1e69c24f1f26f8f07d58d673480dc392bfc4317818c1115265b08a7813ff5b0e', '2838a08c96edfd936aff8fbf99ecbb930c2bfca3337dd1482eb5fccdb80d5a04'],
        ] as [$major, $build, $rtorrentPin, $libtorrentPin]) {
            $result = $this->fixture(['major' => $major, 'stepRc' => 19]);
            $this->assertSame(null, $result['error']);
            $this->assertSame(1, $result['returned']);
            $this->assertSame([
                ['archive', 'rtorrent 0.9.'.$build.' source', 'https://pulsedmedia.com/remote/pkg/rtorrent-0.9.'.$build.'.tar.gz',
                    $rtorrentPin, 'rtorrent-0.9.'.$build.'.tar.gz', 'rtorrent-0.9.'.$build, 'Extracting rtorrent source', [], '/tmp'],
                ['archive', 'libtorrent 0.13.'.$build.' source', 'https://pulsedmedia.com/remote/pkg/libtorrent-0.13.'.$build.'.tar.gz',
                    $libtorrentPin, 'libtorrent-0.13.'.$build.'.tar.gz', 'libtorrent-0.13.'.$build, 'Extracting libtorrent source', [], '/tmp'],
            ], $this->events($result, 'archive'));
            $this->assertSame([
                ['step', 'Cleaning legacy libtorrent libraries', 'rm -rf /usr/local/lib/libtorrent*; ldconfig;'],
                ['step', 'Cleaning previous rtorrent sources', 'rm -rf /tmp/rtorrent* /tmp/libtorrent*'],
                ['step', 'Compiling libtorrent', 'cd /tmp/libtorrent-0.13.'.$build.'; rm -f scripts/{libtool,lt*}.m4; ./autogen.sh; ./autogen.sh; ./configure --with-udns --with-posix-fallocate --disable-debug; make -j12; make install; ldconfig'],
                ['step', 'Compiling rtorrent', 'cd /tmp/rtorrent-0.9.'.$build.'; rm -f scripts/{libtool,lt*}.m4; make clean; ./autogen.sh; ./autogen.sh; ./configure --with-xmlrpc-c --disable-debug; make -j12; make install;'],
                ['step', 'Killing rtorrent processes', 'pkill -9 -x rtorrent || [ "$?" -eq 1 ]'],
                ['step', 'Killing rtorrent main processes', 'pkill -9 -x "rtorrent main" || [ "$?" -eq 1 ]'],
                ['step', 'Killing rtorrent binary processes', 'pkill -9 -f "^/usr/local/bin/rtorrent([[:space:]]|$)" || [ "$?" -eq 1 ]'],
            ], $this->events($result, 'step'));
            $this->assertSame([
                ['version', 'rtorrent -h'], ['distro'], ['read', '/etc/debian_version'],
                ['command', 'apt-get install -y libudns0 libudns-dev libcppunit-dev'],
                ['shell', "dpkg-query -W -f='\${Version}' libssl3 2>/dev/null"],
                ['command', 'apt-get install -y libssl-dev=3.0.0-1'],
                ['exec', 'pkg-config --exists libcrypto 2>/dev/null'],
                ['exec', 'pkg-config --exists libcrypto 2>/dev/null'],
            ], array_slice($result['events'], 0, 8));
            $this->assertSame([
                ['exists', '/usr/local/lib/libxmlrpc_client.a'], ['archive'], ['archive'],
                ['step', 'Compiling libtorrent'], ['step', 'Compiling rtorrent'],
                ['step', 'Killing rtorrent processes'], ['step', 'Killing rtorrent main processes'],
                ['step', 'Killing rtorrent binary processes'], ['exists', '/etc/seedbox/config/template.rtorrent.rc'],
                ['read', '/etc/seedbox/config/template.rtorrent.rc'], ['normalize', 'raw template'],
                ['write', '/etc/seedbox/config/template.rtorrent.rc'], ['is_file', '/usr/local/bin/rtorrent'],
                ['verify', '/usr/local/bin/rtorrent -h >/dev/null 2>&1'],
                ['is_file', '/var/log/pmss/rtorrent-build-failed'], ['unlink', '/var/log/pmss/rtorrent-build-failed'],
            ], array_map(static function (array $event): array {
                return array_slice($event, 0, $event[0] === 'archive' ? 1 : 2);
            }, array_slice($result['events'], 10)));
            $this->assertSame([['write', '/etc/seedbox/config/template.rtorrent.rc', 'normalized template', 0]], $this->events($result, 'write'));
            $this->assertSame("*** Updating rTorrent\n**** Remove old rtorrent packages\n**** get new packages\n"
                ."**** uncompressing ...\n**** compiling ....\n***** libtorrent\n***** rtorrent\n"
                ."**** Killing all running rtorrent processes\n**** Updating local .rtorrent.rc template\n"
                ."*** Update done - rtorrent instances will restart within minute\n", $result['output']);
        }
    }

    public function testMissingXmlrpcLibraryRetainsExactCheckoutWorkspaceAndCommands(): void
    {
        $result = $this->fixture(['exists' => ['/usr/local/lib/libxmlrpc_client.a' => false], 'stepRc' => 19]);
        $this->assertSame(['step', 'Checking out and building xmlrpc-c rev 3116',
            'set -e; mkdir -p \'/root/compile\'; rm -rf \'/root/compile/xmlrpc-c\'; '
            .'["svn",["checkout","https:\\/\\/svn.code.sf.net\\/p\\/xmlrpc-c\\/code\\/advanced","\\/root\\/compile\\/xmlrpc-c","-r","3116"]]'
            .'; cd \'/root/compile/xmlrpc-c\'; ./configure; make -j12; make install; ldconfig'], $this->events($result, 'step')[2]);
        $this->assertStringContainsString("**** Updating xmlrpc-c to rev 3116\n**** get new packages\n", $result['output']);
        $this->assertSame(null, $result['error']);
        $this->assertSame(2, count($this->events($result, 'archive')));
    }

    public function testArchiveRefusalShortCircuitsLaterExtractionCompilationAndActivation(): void
    {
        foreach (['rtorrent 0.9.8-udns source', 'libtorrent 0.13.8-udns source'] as $index => $label) {
            $result = $this->fixture(['archiveFailure' => $label]);
            $this->assertSame($index + 1, count($this->events($result, 'archive')));
            $this->assertSame(['Cleaning legacy libtorrent libraries', 'Cleaning previous rtorrent sources'], array_column($this->events($result, 'step'), 1));
            $this->assertSame([], $this->events($result, 'write'));
            $this->assertSame([], $this->events($result, 'verify'));
            $this->assertSame(null, $result['returned']);
            $this->assertSame("*** Updating rTorrent\n**** Remove old rtorrent packages\n**** get new packages\n**** uncompressing ...\n", $result['output']);
        }
    }

    public function testEitherMissingPinRefusesBeforeAnyExtraction(): void
    {
        foreach (['rtorrent-0.9.8-udns.tar.gz', 'libtorrent-0.13.8-udns.tar.gz'] as $archive) {
            $result = $this->fixture(['missingPin' => $archive]);
            $this->assertSame([], $this->events($result, 'archive'));
            $this->assertSame([], $this->events($result, 'verify'));
            $this->assertSame([['log', '[WARN] Missing checksum for rtorrent/libtorrent tarballs; aborting']], $this->events($result, 'log'));
            $this->assertSame("*** Updating rTorrent\n**** Remove old rtorrent packages\n**** get new packages\n", $result['output']);
            $this->assertSame(null, $result['error']);
        }
    }
}
