<?php
/** Verify finite monthly usage in scripts/lib/traffic/storage.php before consumers use it. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';
require_once dirname(__DIR__, 2).'/user/traffic.php';

class TrafficRawMonthFiniteSafetyTest extends LibraryFixtureTestCase
{
    private const NON_FINITE = [INF, -INF, NAN, '1e309', '-1e309', '9e99999', '-9e99999'];

    public function testNonFiniteMonthlyValuesRemainUnavailable(): void
    {
        foreach (self::NON_FINITE as $index => $month) {
            // A valid adjacent window must not conceal a corrupt monthly total.
            $payload = ['raw' => ['month' => $month, 'week' => 1024]];
            $this->assertSame(null, \pmssTrafficRawMonthMiB($payload), 'case '.$index);
        }
    }

    public function testFiniteConversionsKeepZerosSignsFractionsAndExponentNotation(): void
    {
        foreach ([[0, 0.0], ['0', 0.0], [1536, 1536.0], [1536.4, 1536.4],
            ['1536.4', 1536.4], [-12, -12.0], ['-12.5', -12.5], ['1e3', 1000.0],
            ['-1e-300', -1e-300], [PHP_INT_MAX, (float) PHP_INT_MAX],
            [PHP_FLOAT_MAX, PHP_FLOAT_MAX], [-PHP_FLOAT_MAX, -PHP_FLOAT_MAX]] as [$month, $expected]) {
            $this->assertSame($expected, \pmssTrafficRawMonthMiB(['raw' => ['month' => $month]]));
        }
    }

    public function testMalformedContainersAndValuesStayUnavailableWithoutConversions(): void
    {
        $object = \pmssTestingStringableValue('1024', new \RuntimeException('Unexpected conversion'));
        $stream = fopen('php://memory', 'r+');
        set_error_handler(static function ($severity, $message) { throw new \ErrorException($message, 0, $severity); });
        try {
            foreach ([null, false, true, '', 'not numeric', 'INF', 'NAN', "1\0", [], $object, $stream] as $month) {
                $this->assertSame(null, \pmssTrafficRawMonthMiB(['raw' => ['month' => $month]]));
            }
            foreach ([[], ['raw' => []], ['raw' => ['week' => 1024]]] as $payload) {
                $this->assertSame(null, \pmssTrafficRawMonthMiB($payload));
            }
            foreach ([null, false, true, 1024, '1024', $object, $stream] as $raw) {
                $this->assertSame(null, \pmssTrafficRawMonthMiB(['raw' => $raw]));
            }
        } finally {
            restore_error_handler();
            fclose($stream);
        }
    }

    public function testRootOwnedReaderRejectsNonFiniteMonthAndKeepsFinitePayloadBytes(): void
    {
        // Intercept metadata and data acquisition, so this needs neither root nor host files.
        $this->assertSame(array_fill(0, 12, true), $this->pmssRunInlinePhpJson(
            $this->pmssLibraryFixture('TrafficMonthFiniteFixture', 'scripts/lib/traffic/storage.php', 'require_once '.
            var_export($this->pmssRepoPath('scripts/lib/traffic/storage.php'), true).';'.<<<'PHP'
function stat($path) { return ['uid' => 0, 'gid' => 0, 'mode' => 0100640]; }
function posix_getgrgid($gid) { return ['name' => 'root']; }
function pmssReadSerializedArrayFile($path) {
    return unserialize($GLOBALS['serialized'], ['allowed_classes' => false]);
}
PHP
            ).FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([INF, -INF, NAN, '1e309', '-1e309', '9e99999', '-9e99999'] as $month) {
    $serialized = serialize(['raw' => ['month' => $month, 'week' => 1024]]);
    $rows[] = pmssTrafficReadRootOwnedStatsPayload('/fixture/stats/fixtur01', 'fixtur01') === null;
}
foreach ([0, '0', -12, '1536.4', PHP_FLOAT_MAX] as $month) {
    // Only the monthly field is consumed here; preserve other fields and their original types.
    $payload = ['daily' => [], 'raw' => ['week' => 'unused', 'month' => $month], 'extra' => true];
    $serialized = serialize($payload);
    $rows[] = pmssTrafficReadRootOwnedStatsPayload('/fixture/stats/fixtur01', 'fixtur01') === $payload;
}
PHP)));
    }

    public function testSerializedDisplayReaderKeepsItsZeroFallbackAndFiniteRounding(): void
    {
        $root = $this->pmssMakeTempDir('pmss-traffic-month-finite-');
        foreach (self::NON_FINITE as $index => $month) {
            $path = $root.'/invalid-'.$index;
            $this->pmssWriteSerializedFixture($path, ['raw' => ['month' => $month]]);
            $this->assertSame(0, \pmssReadUserTrafficMonth($path));
        }
        foreach ([[0, 0], ['1536.4', 1536], [-12.5, -13], ['1e3', 1000]] as $index => [$month, $expected]) {
            $path = $root.'/finite-'.$index;
            $this->pmssWriteSerializedFixture($path, ['raw' => ['month' => $month]]);
            $this->assertSame($expected, \pmssReadUserTrafficMonth($path));
        }
    }
}
