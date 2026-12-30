<?php
/** Host and public-name access logs omit query strings and Referers (ADR 0378, Refs #1368, #1451). */
namespace PMSS\Tests;

require_once __DIR__.'/NginxNoArgsLogFixture.php';

class NginxPublicNameNoArgsLogTest extends WebServerTestCase
{
    use NginxNoArgsLogFixture;

    public function testUc10RenderedConfigPassesNginxConfigTest(): void
    {
        [$nginx, , $dir, $path] = $this->render(true);
        $test = $this->pmssExecShellCommand($this->pmssNginxFixtureCommand($nginx, $dir, $path, true));
        $this->assertSame(0, $test['rc'], 'nginx -t: '.$test['output']);
        $this->assertStringContainsString('test is successful', $test['output']);
    }

    public function testUc01PublicNameOverHttpLogsPathWithoutQueryOrReferer(): void
    {
        $this->assertPrivate($this->serve([['c8', '/dir/a.txt']])[0], '/dir/a.txt');
    }

    public function testUc02PublicNameOverHttpsListenerLogsPathWithoutQueryOrReferer(): void
    {
        $this->assertPrivate($this->serve([['c4', '/dir/a.txt']])[0], '/dir/a.txt');
    }

    public function testUc03SuspendedPublicNameLogsNoQueryOrReferer(): void
    {
        $fields = $this->assertPrivate($this->serve([['S8', '/dir/a.txt']])[0], '/dir/a.txt');
        $this->assertSame('302', $fields[8]);
    }

    public function testUc04MovedPublicNameLogsNoQueryOrReferer(): void
    {
        $fields = $this->assertPrivate($this->serve([['M4', '/dir/a.txt']])[0], '/dir/a.txt');
        $this->assertSame('200', $fields[8]);
    }

    /** A decoded path would split at the space and push the status out of field 9. */
    public function testUc05EncodedSpaceStaysOneFieldForWhitespaceReaders(): void
    {
        $fields = $this->assertPrivate($this->serve([['c8', '/my%20dir/a%20b.mkv']])[0], '/my%20dir/a%20b.mkv');
        $this->assertSame('200', $fields[8]);
    }

    /** Redirects log the client-supplied user name in the field login readers consume. */
    public function testUc06AuthenticatedWebdavKeepsUserPathAndStatusFields(): void
    {
        $line = $this->serve([['c4', '/webdav-fixtur01/f.txt', ['-u', 'fixtur01:pw']]])[0];
        $fields = $this->assertPrivate($line, '/webdav-fixtur01/f.txt');
        $this->assertSame('fixtur01', $fields[2]);
        $this->assertSame(1, preg_match('~^/(user|webdav)-'.$fields[2].'(/|$)~', $fields[6]));
        $this->assertSame(1, preg_match('/^[23][0-9][0-9]$/', $fields[8]));
    }

    public function testUc07ProxiedRequestKeepsWatchdogHealthyEvidence(): void
    {
        $line = $this->serve([['c8', '/dir/a.txt']])[0];
        $this->assertSame(['port' => $this->logPorts[2], 'outcome' => 'healthy'], \pmssLighttpdWatchdogNginxEventParse($line));
    }

    /** Moved from LighttpdWatchdogNginxLogTest: parse a real host log, not template strings. */
    public function testNginxTemplateEmitsTheParserSuffix(): void
    {
        $line = $this->serve([['h8', '/user-fixtur01/a.txt']])[0];
        $this->assertSame(['port' => $this->logPorts[2], 'outcome' => 'healthy'], \pmssLighttpdWatchdogNginxEventParse($line));
    }

    public function testUc08DownLighttpdStillYieldsWatchdogFailureEvidence(): void
    {
        $line = $this->serve([['c8', '/dir/a.txt']], false)[0];
        $this->assertPrivate($line, '/dir/a.txt');
        $this->assertSame(['port' => $this->logPorts[2], 'outcome' => 'failure'], \pmssLighttpdWatchdogNginxEventParse($line));
    }

    /** Keep the historical method name while testing the new query-free host default. */
    public function testUc09MainHostBlockKeepsCombinedFormat(): void
    {
        $this->assertPrivate($this->serve([['h8', '/user-fixtur01/a.txt']])[0], '/user-fixtur01/a.txt');
    }

    /** Every rendered location and error target must retain privacy with the backend up or stopped. */
    public function testHostLocationsAndErrorTargetsOmitQueryAndReferer(): void
    {
        foreach ([true, false] as $upstream) {
            foreach ($this->serve([], $upstream, true) as $line) {
                $fields = preg_split('/\s+/', trim($line));
                $this->assertPrivate($line, $fields[6]);
                $this->assertSame(1, preg_match('/^[2345][0-9]{2}$/', $fields[8]), $line);
            }
        }
    }

    /** A URI error_page internally rewrites POST to GET; the access line must keep POST. */
    public function testPostOnUriErrorPageKeepsOriginalMethod(): void
    {
        foreach (['h8', 'h4'] as $listener) {
            $line = $this->serve([[$listener, '/user-fixtur01/a.txt', ['-X', 'POST', '-d', '']]], false)[0];
            $this->assertSame('502', $this->assertPrivate($line, '/user-fixtur01/a.txt', 'POST')[8]);
        }
    }

    /** Invalid lines never expose raw bytes or collapse the request's three whitespace tokens. */
    public function testRejectedRequestsKeepThreeTokensAndStatusInFieldNine(): void
    {
        $tail = " HTTP/1.1\r\nHost: localhost\r\nReferer: ".$this->logReferer."\r\nConnection: close\r\n\r\n";
        foreach (["\x16\x03\x01zzQuerySecret\r\n\r\n", 'GET /'.str_repeat('x', 40000).$this->logQuery.$tail,
            'GET /../zzQuerySecret'.$this->logQuery.$tail] as $bytes) {
            $line = $this->serve([['h8', '', [], $bytes]])[0];
            $this->assertStringNotContainsString('zzQuerySecret', $line);
            $this->assertStringNotContainsString('zzRefSecret', $line);
            $this->assertSame(1, preg_match('/"([^"\n]*)" (4[0-9]{2}) /', $line, $request), $line);
            $this->assertSame(3, count(explode(' ', $request[1])), $line);
            $this->assertSame($request[2], preg_split('/\s+/', trim($line))[8], $line);
        }
    }

    /** Assert path and method survive without either marked secret in the combined field layout. */
    private function assertPrivate(string $line, string $path, string $method = 'GET'): array
    {
        $this->assertStringNotContainsString('zzQuerySecret', $line);
        $this->assertStringNotContainsString('zzRefSecret', $line);
        $fields = preg_split('/\s+/', trim($line));
        $this->assertSame(['"'.$method, $path, 'HTTP/1.1"'], array_slice($fields, 5, 3), $line);
        $this->assertSame('"-"', $fields[10], $line);
        return $fields;
    }
}
