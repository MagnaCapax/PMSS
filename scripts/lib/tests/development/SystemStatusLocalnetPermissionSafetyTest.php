<?php
/** Verify scripts/lib/systemStatus.php localnet permission evidence without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../systemStatus.php';
require_once __DIR__.'/../../testing/inputFixture.php';

final class SystemStatusLocalnetPermissionSafetyTest extends TestCase
{
    // Fixture order matches file metadata followed by each parent directory.
    private const MODES = ['/etc/seedbox/config/localnet' => 0664, '/etc/seedbox' => 0755, '/etc/seedbox/config' => 0755];

    public function testMalformedMetadataUsesUnreadableReportsWithoutConversion(): void
    {
        $this->pmssAssertNoPhpWarnings(function (): void {
            $this->assertSame([[true, 0], true, false, 0, 0, 0],
                \pmssTestingTextContainerCapture('511', function ($containers, $stream): array {
                    // Integral floats and numeric strings must not certify permission bits.
                    foreach (array_merge([null, false, true, 0.0, 511.0, INF, NAN, '', '0', '511', "511\0"], $containers) as $value) {
                        foreach (array_keys(self::MODES) as $path) {
                            [$row, $reads] = $this->observe(array_replace(self::MODES, [$path => $value]));
                            $detail = $path === '/etc/seedbox/config/localnet' ? 'unable to read localnet file permissions'
                                : 'unable to read permissions for '.$path;
                            $this->assertSame(\pmssStatus('Seedbox localnet (config)', 'ERR', $detail), $row);
                            $this->assertSame(array_keys(self::MODES), $reads);
                        }
                    }
                    // The shared capture also checks conversion hooks and resource ownership.
                    return [is_resource($stream), ftell($stream)];
                }));
        });
    }

    public function testNativeModesKeepAccessBitsFileTypeBitsAndReportBytes(): void
    {
        // Keep the existing mask policy even for type bits and integer extremes.
        foreach ([0, 0600, 0664, 0100664, 0777, -1, PHP_INT_MIN, PHP_INT_MAX] as $fileMode) {
            foreach ([0, 0644, 0755, 0040755, 01777, -1, PHP_INT_MIN, PHP_INT_MAX] as $dirMode) {
                $modes = array_combine(array_keys(self::MODES), [$fileMode, $dirMode, $dirMode]);
                $issues = [];
                if (($fileMode & 0004) === 0) $issues[] = sprintf(
                    '/etc/seedbox/config/localnet mode %o missing world-read (rtorrent users may not read filter)', $fileMode & 0777);
                foreach (['/etc/seedbox', '/etc/seedbox/config'] as $dir) {
                    if (($dirMode & 0001) === 0) $issues[] = sprintf(
                        '%s mode %o missing world-exec (users cannot traverse to localnet)', $dir, $dirMode & 0777);
                }
                [$row, $reads] = $this->observe($modes);
                $this->assertSame(\pmssStatus('Seedbox localnet (config)', $issues === [] ? 'OK' : 'ERR',
                    $issues === [] ? '/etc/seedbox/config/localnet readable via 0664 + traversable dirs' : implode('; ', $issues)), $row);
                $this->assertSame(array_keys(self::MODES), $reads);
            }
        }
    }

    public function testMissingConfigSkipsEveryLaterObservation(): void
    {
        // Missing configuration must not trigger directory or permission callbacks.
        $unexpected = static function (): void { throw new \RuntimeException('unexpected metadata probe'); };
        $this->assertSame(\pmssStatus('Seedbox localnet (config)', 'WARN', '/etc/seedbox/config/localnet missing'),
            \pmssSystemStatusLocalnetConfigCheck(static function (): bool { return false; }, $unexpected, $unexpected));
    }

    public function testMissingParentsSkipTheirMetadataAndKeepIssueOrder(): void
    {
        // Skipping one missing parent must still allow the other parent to be inspected.
        foreach ([['/etc/seedbox'], ['/etc/seedbox/config'], ['/etc/seedbox', '/etc/seedbox/config']] as $missing) {
            [$row, $reads] = $this->observe(self::MODES, $missing);
            $this->assertSame(\pmssStatus('Seedbox localnet (config)', 'ERR', implode('; ', array_map(
                static function ($path): string { return $path.' missing'; }, $missing))), $row);
            $this->assertSame(array_values(array_diff(array_keys(self::MODES), $missing)), $reads);
        }
    }

    public function testUnavailableAndDeniedMetadataKeepCombinedIssueOrder(): void
    {
        // An unreadable observation must not suppress a later access-bit failure.
        [$row, $reads] = $this->observe(array_combine(array_keys(self::MODES), [false, false, 0644]));
        $this->assertSame(\pmssStatus('Seedbox localnet (config)', 'ERR',
            'unable to read localnet file permissions; unable to read permissions for /etc/seedbox; '
            .'/etc/seedbox/config mode 644 missing world-exec (users cannot traverse to localnet)'), $row);
        $this->assertSame(array_keys(self::MODES), $reads);
    }

    public function testMetadataFaultsKeepIdentityAndStopAtTheFailingObservation(): void
    {
        // Validation handles returned evidence; thrown faults still propagate unchanged.
        foreach ([\RuntimeException::class, \Error::class] as $kind) {
            foreach (array_keys(self::MODES) as $offset => $target) {
                $fault = new $kind('metadata failure');
                $reads = [];
                $read = static function ($path) use (&$reads, $target, $fault): int {
                    $reads[] = $path;
                    if ($path === $target) throw $fault;
                    return self::MODES[$path];
                };
                $this->assertSame([null, $fault], \pmssTestingOperationCapture('pmssSystemStatusLocalnetConfigCheck', [
                    static function (): bool { return true; }, static function (): bool { return true; }, $read,
                ]));
                $this->assertSame(array_slice(array_keys(self::MODES), 0, $offset + 1), $reads);
            }
        }
    }

    /** Supply all presence and metadata observations in memory, recording only permission reads. */
    private function observe(array $modes, array $missing = []): array
    {
        $reads = [];
        $row = \pmssSystemStatusLocalnetConfigCheck(
            static function (): bool { return true; },
            static function ($path) use ($missing): bool { return !in_array($path, $missing, true); },
            static function ($path) use ($modes, &$reads) { $reads[] = $path; return $modes[$path]; }
        );
        return [$row, $reads];
    }
}
