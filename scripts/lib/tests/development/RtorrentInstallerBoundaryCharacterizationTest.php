<?php
/** Lock legacy rTorrent prerequisite refusals, activation fallbacks and thrown-effect boundaries. */
namespace PMSS\Tests;

require_once __DIR__.'/RtorrentInstallerFixtureTest.php';

class RtorrentInstallerBoundaryCharacterizationTest extends TestCase
{
    use RtorrentInstallerFixture;

    public function testDependencyFallbackPreservesVersionValidationAndBothProbes(): void
    {
        foreach (['', 'not-a-version', '3.0;command', "3.0\nextra", '3.0.0-1', ' 3:3.0.0~rc1+deb12-1 ' ] as $ssl) {
            foreach ([[1, 0], [1, 1], [0, 1], [0, 0]] as $probes) {
                $result = $this->fixture(['ssl' => $ssl, 'prereqs' => $probes, 'commandRc' => 17]);
                $commands = [['command', 'apt-get install -y libudns0 libudns-dev libcppunit-dev']];
                if (in_array($ssl, ['3.0.0-1', ' 3:3.0.0~rc1+deb12-1 '], true)) {
                    $commands[] = ['command', 'apt-get install -y libssl-dev='.trim($ssl)];
                }
                if ($probes[0] !== 0) $commands[] = ['command', 'apt-get install -y libssl-dev'];
                $this->assertSame($commands, $this->events($result, 'command'));
                $this->assertSame([['exec', 'pkg-config --exists libcrypto 2>/dev/null'],
                    ['exec', 'pkg-config --exists libcrypto 2>/dev/null']], $this->events($result, 'exec'));
                if ($probes[1] !== 0) {
                    $this->assertSame([], $this->events($result, 'step'));
                    $this->assertSame([], $this->events($result, 'exists'));
                    $this->assertSame([], $this->events($result, 'archive'));
                    $this->assertSame("*** Updating rTorrent\n", $result['output']);
                    $this->assertSame([['write', '/var/log/pmss/rtorrent-build-failed',
                        "STAMP libcrypto-prereq-missing\n", FILE_APPEND]], $this->events($result, 'write'));
                    $this->assertSame([['log', '[ERR] rtorrent rebuild BLOCKED: pkg-config libcrypto missing — version-matched '
                        .'libssl-dev (=installed libssl3 '.trim($ssl).') is unavailable in the repo. Not wiping existing '
                        .'libtorrent libraries; rtorrent left as-is. Do NOT release the PECL-ssh2 libssl3 hold; instead make '
                        .'the matching libssl-dev available, then re-run update. See GH #662.']], $this->events($result, 'log'));
                } else {
                    $this->assertSame(2, count($this->events($result, 'archive')));
                }
                $this->assertSame(null, $result['error']);
            }
        }
    }

    public function testTemplateAbsenceAndUnusableReadsStillReachVerification(): void
    {
        foreach ([['exists' => ['/etc/seedbox/config/template.rtorrent.rc' => false]],
            ['template' => false], ['template' => ''], ['template' => 'raw template']] as $state) {
            $result = $this->fixture($state);
            $usable = ($state['template'] ?? null) === 'raw template';
            $this->assertSame($usable ? [['write', '/etc/seedbox/config/template.rtorrent.rc', 'normalized template', 0]] : [],
                $this->events($result, 'write'));
            $this->assertSame($usable ? [['normalize', 'raw template']] : [], $this->events($result, 'normalize'));
            $this->assertSame([['verify', '/usr/local/bin/rtorrent -h >/dev/null 2>&1']], $this->events($result, 'verify'));
            $notice = !isset($state['exists']) && !$usable ? "**** Skipping template update (failed to read template)\n" : '';
            $this->assertSame($notice !== '', strpos($result['output'], 'Skipping template update') !== false);
            $this->assertSame(null, $result['error']);
        }
    }

    public function testVerificationRefusalRetainsFailureMarkerAndSuccessClearsOnlyAnExistingOne(): void
    {
        foreach ([false, true] as $binary) {
            foreach ([false, true] as $verified) {
                foreach ([false, true] as $marker) {
                    $result = $this->fixture(['files' => ['/usr/local/bin/rtorrent' => $binary,
                        '/var/log/pmss/rtorrent-build-failed' => $marker], 'verified' => $verified,
                        'writeResult' => false, 'unlinkResult' => false]);
                    $this->assertSame($binary ? [['verify', '/usr/local/bin/rtorrent -h >/dev/null 2>&1']] : [], $this->events($result, 'verify'));
                    $this->assertSame($binary && $verified && $marker ? [['unlink', '/var/log/pmss/rtorrent-build-failed']] : [], $this->events($result, 'unlink'));
                    $writes = [['write', '/etc/seedbox/config/template.rtorrent.rc', 'normalized template', 0]];
                    if (!$binary || !$verified) $writes[] = ['write', '/var/log/pmss/rtorrent-build-failed', "STAMP post-build-verify-failed\n", FILE_APPEND];
                    $this->assertSame($writes, $this->events($result, 'write'));
                    $this->assertSame($binary && $verified, strpos($result['output'], '*** Update done') !== false);
                    $this->assertSame($binary && $verified ? [] : [['log', '[ERR] rtorrent rebuild FAILED verification: /usr/local/bin/rtorrent does not load/run after build '
                        .'(check `ldd /usr/local/bin/rtorrent` for missing libtorrent.so/libcppunit). rTorrent is DOWN on this host. See GH #662.']], $this->events($result, 'log'));
                    $this->assertSame(null, $result['error']);
                }
            }
        }
    }

    public function testThrowablesStopAtTheSameHostEffectWithoutLaterActivation(): void
    {
        foreach ([
            'command:apt-get install -y libudns0 libudns-dev libcppunit-dev',
            'exec:pkg-config --exists libcrypto 2>/dev/null',
            'step:Checking out and building xmlrpc-c rev 3116',
            'archive:rtorrent 0.9.8-udns source', 'archive:libtorrent 0.13.8-udns source',
            'step:Compiling libtorrent', 'step:Compiling rtorrent', 'step:Killing rtorrent processes',
            'read:/etc/seedbox/config/template.rtorrent.rc', 'write:/etc/seedbox/config/template.rtorrent.rc',
            'verify:/usr/local/bin/rtorrent -h >/dev/null 2>&1', 'unlink:/var/log/pmss/rtorrent-build-failed',
        ] as $boundary) {
            $result = $this->fixture(['throwAt' => $boundary, 'exists' => ['/usr/local/lib/libxmlrpc_client.a' => false]]);
            $this->assertSame(['RuntimeException', 'fixture fault'], $result['error']);
            $last = end($result['events']);
            $this->assertSame($boundary, $last[0].':'.$last[1]);
            $this->assertSame(false, strpos($result['output'], '*** Update done') !== false);
        }
    }
}
