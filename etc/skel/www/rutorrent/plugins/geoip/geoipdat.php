<?php
/*
 * Pure-PHP reader for the legacy GeoIP country databases (GeoIP.dat, GeoIPv6.dat).
 *
 * Debian 12 dropped the php-geoip extension but still ships the country
 * databases (geoip-database). This file supplies the few extension functions
 * lookup.php and init.php call, only when the extension is absent and the
 * database is readable, so hosts that still have the extension are unchanged.
 * It stays inside the plugin directory: customer PHP never requires /scripts.
 */

// Country edition layout: binary trie, two 3-byte little-endian records per
// node; a record at or above this value is a leaf holding the country id.
const GEOIPDAT_COUNTRY_BEGIN = 16776960;
// Debian's geoip-database location; PMSS_GEOIP_DIR points tests at a fixture directory.
const GEOIPDAT_DIR_DEFAULT = '/usr/share/GeoIP';
function geoipdatDir()
{
	$dir = getenv('PMSS_GEOIP_DIR');
	return ($dir !== false && $dir !== '') ? rtrim($dir, '/') : GEOIPDAT_DIR_DEFAULT;
}

// Country ids in database order (index 0 = unknown).
function geoipdatCountryCodes()
{
	return explode(',', ',AP,EU,AD,AE,AF,AG,AI,AL,AM,CW,AO,AQ,AR,AS,AT,AU,AW,AZ,BA,BB,BD,BE,BF,BG,BH,BI,BJ,BM,BN,BO,BR,BS,BT,BV,BW,BY,BZ,CA,CC,CD,CF,CG,CH,CI,CK,CL,CM,CN,CO,CR,CU,CV,CX,CY,CZ,DE,DJ,DK,DM,DO,DZ,EC,EE,EG,EH,ER,ES,ET,FI,FJ,FK,FM,FO,FR,SX,GA,GB,GD,GE,GF,GH,GI,GL,GM,GN,GP,GQ,GR,GS,GT,GU,GW,GY,HK,HM,HN,HR,HT,HU,ID,IE,IL,IN,IO,IQ,IR,IS,IT,JM,JO,JP,KE,KG,KH,KI,KM,KN,KP,KR,KW,KY,KZ,LA,LB,LC,LI,LK,LR,LS,LT,LU,LV,LY,MA,MC,MD,MG,MH,MK,ML,MM,MN,MO,MP,MQ,MR,MS,MT,MU,MV,MW,MX,MY,MZ,NA,NC,NE,NF,NG,NI,NL,NO,NP,NR,NU,NZ,OM,PA,PE,PF,PG,PH,PK,PL,PM,PN,PR,PS,PT,PW,PY,QA,RE,RO,RU,RW,SA,SB,SC,SD,SE,SG,SH,SI,SJ,SK,SL,SM,SN,SO,SR,ST,SV,SY,SZ,TC,TD,TF,TG,TH,TJ,TK,TM,TN,TO,TL,TR,TT,TV,TW,TZ,UA,UG,UM,US,UY,UZ,VA,VC,VE,VG,VI,VN,VU,WF,WS,YE,YT,RS,ZA,ZM,ME,ZW,A1,A2,O1,AX,GG,IM,JE,BL,MF,BQ,SS,O1');
}

// Country code for an IPv4 or IPv6 literal (brackets allowed), false when
// unknown or unreadable. $v4File/$v6File are the database paths.
function geoipdatCountryCode($ip, $v4File, $v6File)
{
	$ip = trim($ip, "[] \t\r\n");
	$bin = @inet_pton($ip);
	if ($bin === false)
		return false;
	$v6 = (strlen($bin) == 16);
	$fh = @fopen($v6 ? $v6File : $v4File, 'rb');
	if (!$fh)
		return false;
	$node = 0;
	$result = false;
	$depth = $v6 ? 127 : 31;
	for ($bit = 0; $bit <= $depth; $bit++)
	{
		// Walk from the most significant bit; each node is 6 bytes.
		if (fseek($fh, 6 * $node) !== 0 || strlen($rec = fread($fh, 6)) != 6)
			break;
		$next = unpack('V', substr($rec, (ord($bin[$bit >> 3]) >> (7 - ($bit & 7)) & 1) * 3, 3)."\0");
		$node = $next[1];
		if ($node >= GEOIPDAT_COUNTRY_BEGIN)
		{
			$codes = geoipdatCountryCodes();
			$code = isset($codes[$node - GEOIPDAT_COUNTRY_BEGIN]) ? $codes[$node - GEOIPDAT_COUNTRY_BEGIN] : '';
			$result = ($code === '') ? false : $code;
			break;
		}
	}
	fclose($fh);
	return $result;
}

// Extension look-alikes, defined only when the extension is missing and the
// legacy database is present; lookup.php's city/org/ISP editions are never
// available this way, so geoip_db_avail() answers false for them.
if (!function_exists('geoip_country_code_by_name') && is_readable(geoipdatDir().'/GeoIP.dat'))
{
	foreach (array('GEOIP_CITY_EDITION_REV0' => 6, 'GEOIP_CITY_EDITION_REV1' => 2, 'GEOIP_ORG_EDITION' => 5, 'GEOIP_ISP_EDITION' => 4) as $name => $value)
		if (!defined($name))
			define($name, $value);
	function geoip_db_avail($edition)
	{
		return false;
	}
	function geoip_country_code_by_name($host)
	{
		return geoipdatCountryCode($host, geoipdatDir().'/GeoIP.dat', geoipdatDir().'/GeoIPv6.dat');
	}
	function geoip_country_code_by_name_v6($host)
	{
		return geoip_country_code_by_name($host);
	}
}
