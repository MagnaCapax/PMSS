<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update.php';

/**
 * ruTorrent geoip plugin on a host without the php-geoip extension (Debian 12): the peers-list
 * endpoint (lookup.php) and the plugin registration (init.php) run in a PHP process started with
 * -n, so no extension is loaded, against a copy of the shipped ruTorrent tree and a fixture
 * country database.
 */
class GeoipPluginEndpointTest extends TestCase
{
    private const COUNTRY_BEGIN = 16776960;
    private const US = 225;
    private const DE = 56;

    private static $tree;

    private function copyOfRutorrent(): string
    {
        if (self::$tree === null || !is_dir(self::$tree)) {
            $dir = $this->pmssMakeTempDir('pmss-geoip-rt-');
            $src = $this->pmssRepoPath('etc/skel/www/rutorrent');
            exec('cp -r '.escapeshellarg($src).' '.escapeshellarg($dir.'/rutorrent').' 2>&1', $out, $rc);
            $this->assertSame(0, $rc, implode("\n", $out));
            self::$tree = $dir.'/rutorrent';
        }
        return self::$tree;
    }

    /** Country trie: 198.51.100.0/24 is US, 203.0.113.0/24 is DE (IPv4); 2001:db8::/32 is US (IPv6). */
    private function databases(string $dir, bool $withV6 = true): void
    {
        $this->pmssWriteFile($dir.'/GeoIP.dat', $this->trie([sprintf('%08b%08b%08b', 198, 51, 100) => self::US, sprintf('%08b%08b%08b', 203, 0, 113) => self::DE]));
        if ($withV6) {
            $this->pmssWriteFile($dir.'/GeoIPv6.dat', $this->trie(['00100000000000010000110110111000' => self::US]));
        }
    }

    private function trie(array $prefixes): string
    {
        $nodes = [[self::COUNTRY_BEGIN, self::COUNTRY_BEGIN]];
        foreach ($prefixes as $bits => $id) {
            $at = 0;
            $last = strlen((string) $bits) - 1;
            foreach (str_split((string) $bits) as $i => $bit) {
                if ($i === $last) {
                    $nodes[$at][(int) $bit] = self::COUNTRY_BEGIN + $id;
                    break;
                }
                if ($nodes[$at][(int) $bit] >= self::COUNTRY_BEGIN) {
                    $nodes[] = [self::COUNTRY_BEGIN, self::COUNTRY_BEGIN];
                    $nodes[$at][(int) $bit] = count($nodes) - 1;
                }
                $at = $nodes[$at][(int) $bit];
            }
        }
        $out = '';
        foreach ($nodes as $pair) {
            foreach ($pair as $record) {
                $out .= substr(pack('V', $record), 0, 3);
            }
        }
        return $out;
    }

    /** Run a harness script in a fresh `php -n` process; returns [exit code, stdout, stderr]. */
    private function php(string $code, string $geoipDir): array
    {
        $script = $this->pmssMakeTempDir('pmss-geoip-run-').'/run.php';
        $this->pmssWriteFile($script, "<?php\n".$code);
        $env = ['PATH' => (string) getenv('PATH'), 'PMSS_GEOIP_DIR' => $geoipDir];
        // Shared-object extensions the ruTorrent code needs (never geoip) are loaded by name; built-in ones only log a harmless notice.
        $args = [PHP_BINARY, '-n', '-d', 'display_errors=stderr'];
        foreach (['json', 'sqlite3', 'mbstring'] as $extension) {
            if (extension_loaded($extension)) {
                $args[] = '-d';
                $args[] = 'extension='.$extension;
            }
        }
        $args[] = $script;
        $proc = proc_open($args, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        $this->assertTrue(is_resource($proc), 'php -n must start');
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($proc), $stdout, $stderr];
    }

    /** POST the given peer addresses to lookup.php as ruTorrent does; returns the decoded JSON answer. */
    private function lookup(array $ips, string $geoipDir): array
    {
        $tree = $this->copyOfRutorrent();
        $post = implode('&', array_map(static function ($ip) { return 'ip='.$ip; }, $ips));
        [$rc, $out, $err] = $this->php(
            'if (extension_loaded("geoip")) { echo "EXTENSION LOADED"; exit(3); }'
            .'chdir('.var_export($tree.'/plugins/geoip', true).');'
            .'$_SERVER["REMOTE_USER"] = "qatst";'
            .'$HTTP_RAW_POST_DATA = '.var_export($post, true).';'
            .'ob_start(); require "lookup.php";',
            $geoipDir
        );
        $this->assertSame(0, $rc, 'lookup.php run failed: '.$out.$err);
        $json = json_decode($out, true);
        $this->assertTrue(is_array($json), 'lookup.php must answer JSON, got: '.$out.$err);
        $byIp = [];
        foreach ($json as $row) {
            $byIp[$row['ip']] = $row['info'];
        }
        return $byIp;
    }

    public function testIpv4PeerGetsItsCountryFlagWithoutTheExtension(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-geoip-db-');
        $this->databases($dir);
        $info = $this->lookup(['198.51.100.8', '203.0.113.9'], $dir);
        $this->assertSame('us', $info['198.51.100.8']['country']);
        $this->assertSame('de', $info['203.0.113.9']['country']);
    }

    public function testIpv6PeerGetsItsCountryFlagWithoutTheExtension(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-geoip-db-');
        $this->databases($dir);
        $info = $this->lookup(['[2001:db8::7]'], $dir);
        $this->assertSame('us', $info['[2001:db8::7]']['country']);
    }

    public function testUnmappedAndGarbagePeersShowTheUnknownFlag(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-geoip-db-');
        $this->databases($dir);
        $info = $this->lookup(['192.0.2.9', 'not-an-ip', '198.51.100.8%3Bid', '..%2F..%2Fetc%2Fpasswd'], $dir);
        foreach (['192.0.2.9', 'not-an-ip', '198.51.100.8%3Bid', '..%2F..%2Fetc%2Fpasswd'] as $peer) {
            $this->assertSame('un', $info[$peer]['country'], $peer);
        }
    }

    public function testMissingDatabaseKeepsThePeerListWorkingWithUnknownFlags(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-geoip-empty-');
        $info = $this->lookup(['198.51.100.8'], $dir);
        $this->assertSame('un', $info['198.51.100.8']['country']);
        $this->assertTrue(array_key_exists('host', $info['198.51.100.8']));
    }

    /** An account whose delivery of the reader failed (full quota) must keep a working plugin: the include is not fatal. */
    public function testPluginFilesWithoutTheReaderStillAnswer(): void
    {
        $reader = $this->copyOfRutorrent().'/plugins/geoip/geoipdat.php';
        $this->assertTrue(rename($reader, $reader.'.away'));
        try {
            $dir = $this->pmssMakeTempDir('pmss-geoip-db-');
            $this->databases($dir);
            $info = $this->lookup(['198.51.100.8'], $dir);
            $this->assertSame('un', $info['198.51.100.8']['country']);
            $answer = json_decode($this->registration($dir), true);
            $this->assertTrue($answer['registered'], 'init.php still registers the plugin');
        } finally {
            rename($reader.'.away', $reader);
        }
    }

    public function testMissingIpv6DatabaseOnlyAffectsIpv6Peers(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-geoip-db-');
        $this->databases($dir, false);
        $info = $this->lookup(['198.51.100.8', '[2001:db8::7]'], $dir);
        $this->assertSame('us', $info['198.51.100.8']['country']);
        $this->assertSame('un', $info['[2001:db8::7]']['country']);
    }

    public function testHostNameAndCommentColumnsAreStillAnswered(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-geoip-db-');
        $this->databases($dir);
        $info = $this->lookup(['198.51.100.8'], $dir)['198.51.100.8'];
        $this->assertTrue(isset($info['host']) && $info['host'] !== '', 'host column answered');
        $this->assertTrue(array_key_exists('comment', $info), 'comment column answered');
        $this->assertTrue(strpos($info['country'], '(') === false, 'no city/org/ISP suffix without those editions');
    }

    public function testRepeatedLookupGivesTheSameAnswer(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-geoip-db-');
        $this->databases($dir);
        $this->assertSame($this->lookup(['198.51.100.8', '203.0.113.9'], $dir), $this->lookup(['198.51.100.8', '203.0.113.9'], $dir));
    }

    private function registration(string $geoipDir): string
    {
        $tree = $this->copyOfRutorrent();
        [$rc, $out, $err] = $this->php(
            'chdir('.var_export($tree.'/plugins/geoip', true).');'
            .'$_SERVER["REMOTE_USER"] = "qatst";'
            .'require_once "../../php/util.php";'
            .'$plugin = array("name" => "geoip"); $pInfo = array("perms" => 0);'
            .'$theSettings = new class { public $registered = false; function registerPlugin($n, $p) { $this->registered = true; } };'
            .'$jResult = ""; require "init.php";'
            .'echo json_encode(array("registered" => $theSettings->registered, "js" => $jResult));',
            $geoipDir
        );
        $this->assertSame(0, $rc, 'init.php run failed: '.$out.$err);
        return $out;
    }

    public function testPluginAnnouncesCountryLookupToTheBrowserWhenTheDatabaseIsReadable(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-geoip-db-');
        $this->databases($dir);
        $answer = json_decode($this->registration($dir), true);
        $this->assertTrue($answer['registered']);
        $this->assertTrue(strpos($answer['js'], 'plugin.retrieveCountry = true;') !== false, $answer['js']);
    }

    public function testPluginStaysRegisteredWithoutCountryLookupWhenNoDatabaseExists(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-geoip-empty-');
        $answer = json_decode($this->registration($dir), true);
        $this->assertTrue($answer['registered'], 'host and comment columns keep the plugin registered');
        $this->assertTrue(strpos($answer['js'], 'retrieveCountry') === false, $answer['js']);
        $this->assertTrue(strpos($answer['js'], 'plugin.retrieveHost = true;') !== false, $answer['js']);
    }

    /** An existing account holds the old plugin files; the update run must bring the three new ones. */
    public function testUpdateRunDeliversTheReaderToAnExistingAccount(): void
    {
        $skel = $this->pmssMakeTempDir('pmss-geoip-skel-');
        $homes = $this->pmssMakeTempDir('pmss-geoip-homes-');
        $user = $this->pmssCurrentOwner();
        $home = $homes.'/'.$user;
        $this->pmssEnsureDir($home);
        $files = ['www/rutorrent/plugins/geoip/geoipdat.php', 'www/rutorrent/plugins/geoip/init.php', 'www/rutorrent/plugins/geoip/lookup.php'];
        foreach ($files as $relative) {
            $shipped = (string) file_get_contents($this->pmssRepoPath('etc/skel/'.$relative));
            $this->pmssWriteRelativeFile($skel, $relative, $shipped);
            if (basename($relative) !== 'geoipdat.php') {
                // The account's copy predates the change: no include of the reader.
                $old = preg_replace('/^\s*@include_once\( "geoipdat.php" \);\R/m', '', $shipped);
                $this->assertTrue($old !== $shipped);
                $this->pmssWriteRelativeFile($home, $relative, $old);
            }
        }
        // The update's own skeleton run delivers them; a second run changes nothing.
        $apply = 'require '.var_export($this->pmssRepoPath('scripts/lib/update.php'), true).'; require '.var_export($this->pmssRepoPath('scripts/lib/update/users.php'), true)
            .'; pmssUserApplySkeletonFiles(["user" => '.var_export($user, true).', "home" => getenv("PMSS_HOME_DIR")."/".'.var_export($user, true).']);';
        $this->pmssRunInlinePhp($apply, ['PMSS_SKEL_DIR' => $skel, 'PMSS_HOME_DIR' => $homes], '2>&1');
        $delivered = [];
        foreach ($files as $relative) $delivered[$relative] = file_get_contents($home.'/'.$relative);
        $this->pmssRunInlinePhp($apply, ['PMSS_SKEL_DIR' => $skel, 'PMSS_HOME_DIR' => $homes], '2>&1');
        foreach ($files as $relative) {
            $this->assertSame($delivered[$relative], file_get_contents($home.'/'.$relative), 'second run: '.$relative);
            $this->assertSame(file_get_contents($skel.'/'.$relative), file_get_contents($home.'/'.$relative), $relative);
        }
    }

    public function testAnotherAccountsCopyIsNotTouchedByAnAccountsUpdate(): void
    {
        $skel = $this->pmssMakeTempDir('pmss-geoip-skel-');
        $homes = $this->pmssMakeTempDir('pmss-geoip-homes-');
        $user = $this->pmssCurrentOwner();
        $this->pmssEnsureDir($homes.'/'.$user);
        $this->pmssEnsureDir($homes.'/other');
        $relative = 'www/rutorrent/plugins/geoip/geoipdat.php';
        $this->pmssWriteRelativeFile($skel, $relative, (string) file_get_contents($this->pmssRepoPath('etc/skel/'.$relative)));
        $this->pmssWriteRelativeFile($homes.'/other', $relative, 'their own edit');
        $this->pmssWithEnv(['PMSS_SKEL_DIR' => $skel, 'PMSS_HOME_DIR' => $homes], function () use ($relative, $user): void {
            \updateUserFile($relative, $user);
        });
        $this->assertSame('their own edit', file_get_contents($homes.'/other/'.$relative));
        $this->assertTrue(is_file($homes.'/'.$user.'/'.$relative));
    }
}
