<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/**
 * Country flags in the ruTorrent peers list: the geoip plugin reads the legacy
 * GeoIP.dat itself when the php-geoip extension is gone (Debian 12).
 */
class GeoipDatCountryReaderTest extends TestCase
{
    private const COUNTRY_BEGIN = 16776960;
    // Country id 225 is US in the legacy GeoIP country database.
    private const US = 225;

    private function plugin(string $file = ''): string
    {
        return $this->pmssRepoPath('etc/skel/www/rutorrent/plugins/geoip/'.$file);
    }

    private function reader(): void
    {
        require_once $this->plugin('geoipdat.php');
    }

    /** Build a country trie from [binary prefix string => country id], 3-byte little-endian records. */
    private function database(array $prefixes): string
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

    private function fixtureFiles(): array
    {
        $dir = $this->pmssMakeTempDir('pmss-geoipdat-');
        // 198.51.100.0/24 is US in the IPv4 file; 2001:db8::/32 is US in the IPv6 file.
        $this->pmssWriteFile($dir.'/GeoIP.dat', $this->database([sprintf('%08b%08b%08b', 198, 51, 100) => self::US]));
        $v6 = '0010000000000001'.'0000110110111000';
        $this->pmssWriteFile($dir.'/GeoIPv6.dat', $this->database([$v6 => self::US]));
        return [$dir.'/GeoIP.dat', $dir.'/GeoIPv6.dat', $dir];
    }

    public function testIpv4AndIpv6AddressesResolveThroughTheirOwnDatabase(): void
    {
        $this->reader();
        [$v4, $v6] = $this->fixtureFiles();
        $this->assertSame('US', \geoipdatCountryCode('198.51.100.8', $v4, $v6));
        $this->assertSame('US', \geoipdatCountryCode('[2001:db8::1]', $v4, $v6));
        $this->assertSame(false, \geoipdatCountryCode('192.0.2.9', $v4, $v6), 'An unmapped range is unknown');
        $this->assertSame(false, \geoipdatCountryCode('2001:db9::1', $v4, $v6));
    }

    public function testUnreadableOrMalformedInputIsUnknownNotAnError(): void
    {
        $this->reader();
        [$v4, $v6, $dir] = $this->fixtureFiles();
        $this->assertSame(false, \geoipdatCountryCode('not-an-ip', $v4, $v6));
        $this->assertSame(false, \geoipdatCountryCode('198.51.100.8', $dir.'/missing.dat', $v6));
        $this->pmssWriteFile($dir.'/short.dat', "\x01\x02\x03");
        $this->assertSame(false, \geoipdatCountryCode('198.51.100.8', $dir.'/short.dat', $v6));
    }

    public function testCountryTableHasTheDatabaseSlotsAndUsAtItsId(): void
    {
        $this->reader();
        $codes = \geoipdatCountryCodes();
        $this->assertSame(256, count($codes));
        $this->assertSame('US', $codes[self::US]);
        $this->assertSame('', $codes[0]);
    }

    public function testPluginLoadsTheReaderBeforeItsExtensionChecks(): void
    {
        foreach (['init.php', 'lookup.php'] as $file) {
            $check = '$retrieveCountry = (';
            $source = (string) file_get_contents($this->plugin($file));
            $this->assertTrue(strpos($source, '@include_once( "geoipdat.php" );') !== false, $file.' must load geoipdat.php');
            $this->assertTrue(strpos($source, 'geoipdat.php') < strpos($source, $check), $file.' must load it before the gate');
        }
    }

    /** Where the extension and database both exist, every distinct country in the real file must agree with it. */
    public function testReaderAgreesWithTheExtensionOnTheInstalledDatabase(): void
    {
        $file = '/usr/share/GeoIP/GeoIP.dat';
        if (!function_exists('geoip_country_code_by_name') || !is_readable($file)) {
            throw new SkipTest('php-geoip extension or GeoIP.dat not present');
        }
        $this->reader();
        $data = (string) file_get_contents($file);
        $stack = [[0, 0, 0]];
        $checked = $seen = [];
        while ($stack) {
            [$node, $prefix, $depth] = array_pop($stack);
            for ($side = 0; $side < 2; $side++) {
                $next = unpack('V', substr($data, 6 * $node + 3 * $side, 3)."\0")[1];
                $childPrefix = ($prefix << 1) | $side;
                if ($next < self::COUNTRY_BEGIN && $depth < 31) {
                    $stack[] = [$next, $childPrefix, $depth + 1];
                } elseif ($next >= self::COUNTRY_BEGIN) {
                    $ip = long2ip($childPrefix << (31 - $depth));
                    $id = $next - self::COUNTRY_BEGIN;
                    $seen[$id] = ($seen[$id] ?? 0) + 1;
                    // First four networks of each country, then every 97th overall.
                    if ($seen[$id] <= 4 || array_sum($seen) % 97 === 0) {
                        $checked[$ip] = $id;
                    }
                }
            }
        }
        $this->assertTrue(count($checked) > 100, 'Expected a real database to be walked');
        foreach ($checked as $ip => $id) {
            $this->assertSame(@\geoip_country_code_by_name($ip), \geoipdatCountryCode($ip, $file, '/nonexistent'), $ip.' (country id '.$id.')');
        }
    }
}
