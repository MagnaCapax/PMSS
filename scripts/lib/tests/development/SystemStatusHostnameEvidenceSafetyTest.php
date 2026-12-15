<?php
/** Verify scripts/lib/systemStatus.php hostname evidence without host probes or conversions. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../systemStatus.php';
require_once __DIR__.'/../../testing/inputFixture.php';

final class SystemStatusHostnameEvidenceSafetyTest extends TestCase
{
    public function testMalformedHostnameReadsNeverConvertOrConsumeStreams(): void
    {
        $this->pmssAssertNoPhpWarnings(function (): void {
            $this->assertSame([[true, 0], true, false, 0, 0, 0],
                \pmssTestingTextContainerCapture('fixture.invalid', function ($containers, $stream): array {
                    foreach (array_merge([null, false, true, 0, 1, -1, 0.0, 1.0, INF, NAN], $containers) as $value) {
                        [$rows, $events] = $this->observe($value);
                        $this->assertSame($this->warning('hostname unknown'), $rows['OpenVPN client artifacts']);
                        $this->assertSame([['read', '/etc/hostname']], $events);
                    }
                    return [is_resource($stream), ftell($stream)];
                }));
        });
    }

    public function testNulAnywhereIsRejectedBeforeTrimmingOrArtifactProbes(): void
    {
        foreach (['fixture.invalid', " fixture.invalid\n", ''] as $hostname) {
            foreach (\pmssTestingNulInsertions($hostname) as $value) {
                [$rows, $events] = $this->observe($value);
                $this->assertSame($this->warning('hostname invalid'), $rows['OpenVPN client artifacts']);
                $this->assertSame([['read', '/etc/hostname']], $events);
                $unexpected = static function (): bool { throw new \RuntimeException('unexpected artifact probe'); };
                $this->assertSame($this->warning('hostname invalid'),
                    \pmssSystemStatusOpenvpnClientArtifactCheck($unexpected, $value));
            }
        }
    }

    public function testValidTextPreservesTrimmingPathOrderAndPresenceReports(): void
    {
        foreach (['fixture' => 'openvpn-fixture-pulsedmedia-com',
            'fixture.invalid' => 'openvpn-fixture-invalid', 'FiXtUrE.invalid' => 'openvpn-FiXtUrE-invalid',
            '192.0.2.1' => 'openvpn-192-0-2-1', '0' => 'openvpn-0-pulsedmedia-com'] as $hostname => $base) {
            $hostname = (string) $hostname;
            $names = [$base.'.ovpn', $base.'.crt'];
            foreach ([$hostname, " \t".$hostname."\r\n"] as $value) {
                foreach ([true, false] as $present) {
                    [$rows, $events] = $this->observe($value, $present);
                    $this->assertSame(\pmssStatus('OpenVPN client artifacts', $present ? 'OK' : 'WARN',
                        ($present ? '' : 'missing: ').implode(', ', $names)), $rows['OpenVPN client artifacts']);
                    $this->assertSame([['read', '/etc/hostname'],
                        ['artifact', '/home/'.$names[0]], ['artifact', '/home/'.$names[1]]], $events);
                }
            }
        }
    }

    public function testEmptyAndWhitespaceTextRetainsUnknownHostnameWarning(): void
    {
        foreach (['', ' ', "\t\r\n", "\x0B"] as $value) {
            [$rows, $events] = $this->observe($value);
            $this->assertSame($this->warning('hostname unknown'), $rows['OpenVPN client artifacts']);
            $this->assertSame([['read', '/etc/hostname']], $events);
        }
    }

    public function testInvalidNativeTextRetainsValidationAndSkipsArtifactProbes(): void
    {
        foreach (['bad/host', 'bad host', '-fixture', 'fixture-', 'fixture..invalid', str_repeat('x', 64)] as $value) {
            [$rows, $events] = $this->observe($value);
            $this->assertSame($this->warning('hostname invalid'), $rows['OpenVPN client artifacts']);
            $this->assertSame([['read', '/etc/hostname']], $events);
        }
    }

    public function testComponentOnlyReportSkipsHostnameObservation(): void
    {
        [$rows, $events] = $this->observe(new \stdClass(), true, false);
        $this->assertSame(['os.codename', 'apt.sources'], array_keys($rows));
        $this->assertSame([], $events);
    }

    public function testHostnameReadFaultsKeepTheirIdentityAndSingleObservation(): void
    {
        foreach ([\RuntimeException::class, \Error::class] as $kind) {
            $fault = new $kind('hostname read failure');
            $reads = [];
            $read = static function ($path) use (&$reads, $fault): void { $reads[] = $path; throw $fault; };
            $this->assertSame([null, $fault], \pmssTestingOperationCapture(function () use ($read): array {
                return $this->observe('', true, true, ['readFile' => $read]);
            }));
            $this->assertSame(['/etc/hostname'], $reads);
        }
    }

    /** Supply all observations in memory; only hostname reads and artifact checks are recorded. */
    private function observe($hostname, bool $present = true, bool $system = true, array $overrides = []): array
    {
        $events = [];
        $unexpected = static function (): void { throw new \RuntimeException('unexpected host probe'); };
        $context = array_replace([
            'codename' => 'bookworm', 'sourcesPath' => '/fixture/sources.list', 'probeSpecs' => [],
            'runCommand' => $unexpected, 'isExecutable' => $unexpected, 'pathExists' => $unexpected,
            'isDir' => $unexpected, 'filePerms' => $unexpected, 'readLink' => $unexpected,
            'isLink' => static function (): bool { return false; },
            'isFile' => static function ($path) use (&$events, $present): bool {
                if (strpos($path, '/home/openvpn-') !== 0) return false;
                $events[] = ['artifact', $path];
                return $present;
            },
            'readFile' => static function ($path) use (&$events, $hostname) {
                if ($path !== '/etc/hostname') throw new \RuntimeException('unexpected read');
                $events[] = ['read', $path];
                return $hostname;
            },
        ], $overrides);
        return [array_column(\pmssStatusChecks($context, $system), null, 'name'), $events];
    }

    /** Preserve complete warning rows, including the established diagnostic bytes. */
    private function warning(string $detail): array
    {
        return \pmssStatus('OpenVPN client artifacts', 'WARN', $detail);
    }
}
