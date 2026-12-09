<?php
/** Verify public-hostname nginx logging omits query strings and Referer (#1368). */
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/lighttpd/watchdogNginxLog.php';
require_once dirname(__DIR__, 2).'/nginxConfig/templates.php';
require_once __DIR__.'/../common/TestCase.php';

class NginxPublicLogPrivacyTest extends TestCase
{
    /** Join the quoted parts of one log_format definition from the nginx template. */
    private function logFormat(string $name): string
    {
        $template = $this->pmssReadRepoFile('etc/seedbox/config/template.nginx-conf');
        $this->assertSame(1, preg_match('/log_format '.$name.'\s+(.+?);/s', $template, $format));
        preg_match_all("/'([^']*)'/", $format[1], $parts);
        return implode('', $parts[1]);
    }

    public function testNoargsFormatKeepsPositionsAndWatchdogSuffixWithoutSecrets(): void
    {
        $format = $this->logFormat('pmss_combined_noargs');
        $this->assertStringContainsString('"$request_method $uri $server_protocol"', $format);
        $this->assertStringContainsString('$status $body_bytes_sent "-" "$http_user_agent"', $format);
        foreach (['$request"', '$http_referer', '$request_uri', '$args', '$query_string'] as $leak) {
            $this->assertStringNotContainsString($leak, $format);
        }
        // The lighttpd watchdog parses the end-anchored pmss_* suffix; it must
        // stay byte-identical to the pmss_combined suffix.
        $suffix = 'pmss_request_time="$request_time" pmss_status="$status" pmss_upstream_addr="$upstream_addr" '
            .'pmss_upstream_status="$upstream_status" pmss_upstream_header_time="$upstream_header_time"';
        $this->assertStringContainsString($suffix, $format);
        $this->assertStringContainsString($suffix, $this->logFormat('pmss_combined'));
    }

    public function testWatchdogParsesNoargsLinesLikeCombinedLines(): void
    {
        $format = $this->logFormat('pmss_combined_noargs');
        $line = strtr($format, [
            '$remote_addr' => '192.0.2.10', '$remote_user' => '-', '$time_local' => '08/Dec/2026:12:00:00 +0200',
            '$request_method' => 'GET', '$uri' => '/public-fixtur01/app/', '$server_protocol' => 'HTTP/1.1',
            '$status' => '502', '$body_bytes_sent' => '123', '$http_user_agent' => 'fixture',
            '$request_time' => '0.001', '$upstream_addr' => '127.0.0.1:25000',
            '$upstream_status' => '502', '$upstream_header_time' => '-',
        ])."\n";
        $this->assertStringNotContainsString('api_key', $line);
        $this->assertSame(['port' => 25000, 'outcome' => 'failure'], \pmssLighttpdWatchdogNginxEventParse($line));
    }

    public function testPublicSubdomainBlocksUseTheNoargsFormat(): void
    {
        $templates = \pmssNginxUserSubdomainTemplates();
        $this->assertSame(2, substr_count($templates['public'], 'access_log /var/log/nginx/access.log pmss_combined_noargs;'));
        $this->assertStringNotContainsString('access_log', $templates['publicSuspended']);
    }
}
