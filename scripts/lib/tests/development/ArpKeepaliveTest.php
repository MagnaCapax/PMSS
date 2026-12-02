<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/arpKeepalive.php';

class ArpKeepaliveTest extends TestCase
{
    private const ARP_HEADER = "IP address       HW type     Flags       HW address            Mask     Device\n";

    private function marker(?string $content): string
    {
        $path = $this->pmssMakeTempDir('pmss-arp-keepalive-').'/arp-keepalive';
        return $content === null ? $path : $this->pmssWriteFile($path, $content);
    }

    private function runKeepalive(string $marker, string $route, string $arp, ?array &$sent = null): string
    {
        $sent = [];
        $readers = self::pmssMakeCallbacks(['route' => $route, 'arp' => $arp]);
        return \pmssArpKeepaliveRun(
            $marker,
            $readers['route'],
            $readers['arp'],
            self::pmssMakeCallbacks(['send' => true], $sent)['send']
        );
    }

    public function testNoMarkerIsSilentAndSendsNothing(): void
    {
        $out = $this->runKeepalive($this->marker(null), "10.0.0.9 dev eth0 src 10.0.0.2\n", self::ARP_HEADER, $sent);
        $this->assertEquals('', $out);
        $this->assertSame([], $sent);
    }

    public function testInvalidMarkerContentIsRejectedWithoutSending(): void
    {
        foreach (['not-an-ip', '10.0.0.9; rm -rf /', "10.0.0.9\n10.0.0.8", '::1', '999.1.1.1', ''] as $bad) {
            $out = $this->runKeepalive($this->marker($bad), "10.0.0.9 dev eth0\n", self::ARP_HEADER, $sent);
            $this->assertStringContainsString('skip: marker does not hold a single IPv4 address', $out, 'rejects '.json_encode($bad));
            $this->assertSame([], $sent);
        }
    }

    public function testOffLinkTargetIsSkipped(): void
    {
        $out = $this->runKeepalive($this->marker("10.0.0.9\n"), "10.0.0.9 via 10.0.0.1 dev eth0 src 10.0.0.2\n", self::ARP_HEADER, $sent);
        $this->assertStringContainsString('is not on-link', $out);
        $this->assertSame([], $sent);
    }

    public function testNulMarkerBytesAreRejectedBeforeNormalizationCanAuthorizeSend(): void
    {
        foreach (["\0".'10.0.0.9', "10.0.0.9\0", " \0 10.0.0.9 \n", "10.0.0.9\0\n", "10.0.\0.9"] as $raw) {
            $out = $this->runKeepalive($this->marker($raw), "10.0.0.9 dev eth0\n", self::ARP_HEADER, $sent);
            $this->assertStringContainsString('skip: marker does not hold a single IPv4 address', $out);
            $this->assertSame([], $sent);
        }
    }

    public function testSocketBoundaryValidationAndCleanupWithoutNetworkAccess(): void
    {
        // Replace socket creation with a memory stream; record every request and close.
        $script = 'namespace ArpSocketFixture; require_once '.var_export(dirname(__DIR__, 2).'/testing/filesystem.php', true).';'.<<<'PHP'
use function pmssTestingOperationCapture;
function stream_socket_client($address, &$errno, &$errstr, $timeout) {
    $GLOBALS['requests'][] = [$address, $timeout];
    return $GLOBALS['openFails'] ? false : ($GLOBALS['socket'] = \pmssTestingMemoryStreamCreate());
}
function fwrite($handle, $payload) {
    $GLOBALS['payloads'][] = $payload;
    if ($GLOBALS['failure'] !== null) throw $GLOBALS['failure'];
    return $GLOBALS['writeResult'];
}
function fclose($handle) {
    ++$GLOBALS['closes'];
    return \fclose($handle);
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/arpKeepalive.php', 'ArpSocketFixture');
        $script .= <<<'PHP'
[$ip, $GLOBALS['openFails'], $GLOBALS['writeResult'], $failureType] = json_decode(getenv('PMSS_TEST_ARP_SOCKET'), true);
$GLOBALS['requests'] = $GLOBALS['payloads'] = [];
$GLOBALS['closes'] = 0;
$GLOBALS['socket'] = null;
$GLOBALS['failure'] = $failureType === '' ? null : new $failureType('write failure');
[$result, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\pmssArpKeepaliveSend', [$ip]);
echo json_encode([$result, $GLOBALS['requests'], $GLOBALS['payloads'], $GLOBALS['closes'],
    is_resource($GLOBALS['socket']), $caught === $GLOBALS['failure']]);
PHP;
        foreach (['', 'localhost', '::1', '999.1.1.1', '10.0.0.9:10', "10.0.0.9\n", "\0".'10.0.0.9', "10.0.0.9\0"] as $invalid) {
            $this->assertSame([false, [], [], 0, false, true], $this->pmssRunInlinePhpJson($script, [
                'PMSS_TEST_ARP_SOCKET' => json_encode([$invalid, false, 1, '']),
            ]));
        }
        foreach ([[true, 1, ''], [false, false, ''], [false, 0, ''], [false, 1, ''],
            [false, 1, 'RuntimeException'], [false, 1, 'Error']] as [$openFails, $writeResult, $failureType]) {
            $this->assertSame([
                $failureType !== '' ? null : (!$openFails && $writeResult === 1),
                [['udp://10.0.0.9:9', 1]], $openFails ? [] : ['k'], $openFails ? 0 : 1, false, true,
            ], $this->pmssRunInlinePhpJson($script, [
                'PMSS_TEST_ARP_SOCKET' => json_encode(['10.0.0.9', $openFails, $writeResult, $failureType]),
            ]));
        }
    }

    public function testEmptyRouteOutputIsTreatedAsNotOnLink(): void
    {
        $this->assertFalse(\pmssArpKeepaliveIsOnLink(''));
    }

    public function testAnsweringTargetWarnsAndDoesNotSend(): void
    {
        $arp = self::ARP_HEADER."10.0.0.9         0x1         0x2         52:54:00:aa:bb:cc     *        eth0\n";
        $out = $this->runKeepalive($this->marker('10.0.0.9'), "10.0.0.9 dev eth0 src 10.0.0.2\n", $arp, $sent);
        $this->assertStringContainsString('WARN: target 10.0.0.9 answers', $out);
        $this->assertSame([], $sent);
    }

    public function testUnansweredOnLinkTargetSendsOneDatagram(): void
    {
        $arp = self::ARP_HEADER."\n \t\n10.0.0.9\t0x1 0x0\n 10.0.0.9\t0x1\t0x0 00:00:00:00:00:00 * eth0 \r\n";
        $out = $this->runKeepalive($this->marker(" 10.0.0.9 \n"), "10.0.0.9 dev eth0 src 10.0.0.2\n", $arp, $sent);
        $this->assertSame(['send'], $sent);
        $this->assertStringContainsString('arp-keepalive sent target=10.0.0.9 neighbour=incomplete', $out);
    }

    public function testNeighbourStateMatchesExactAddressOnly(): void
    {
        $arp = self::ARP_HEADER."10.0.0.99        0x1         0x2         52:54:00:aa:bb:cc     *        eth0\n";
        $this->assertEquals('absent', \pmssArpKeepaliveNeighbourState($arp, '10.0.0.9'));
    }

    public function testCronAndLogrotateAreWired(): void
    {
        $this->pmssAssertRepoFileContainsAllStrings('etc/seedbox/config/root.cron', ['*/10 * * * *   root /scripts/cron/arpKeepalive.php >> /var/log/pmss/arpKeepalive.log 2>&1']);
        $this->pmssAssertRepoFileContainsAllStrings('etc/seedbox/config/template.logrotate.pmss', ['/var/log/pmss/arpKeepalive.log {', 'maxsize 16M']);
        $this->pmssAssertRepoFileContainsAllStrings('scripts/cron/arpKeepalive.php', ["require_once __DIR__.'/../lib/arpKeepalive.php';", 'escapeshellarg($ip)']);
    }
}
