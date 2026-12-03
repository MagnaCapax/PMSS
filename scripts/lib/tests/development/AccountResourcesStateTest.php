<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/statsHelpers.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/statsAccountResources.php';
require_once __DIR__.'/../../user/planDisplay.php';

/** Local reader boundaries and render entrypoint, using private temporary account homes. */
class AccountResourcesStateTest extends TestCase
{
    private const VALUES = ['disk=1000,500,1800', 'ram=1024,512', 'traffic=2000,500',
        'cpuw=100,50', 'iow=100,50', 'threads=100,50', 'bonus=30,30'];

    public function testCustomerSchemaMatchesTheOperatorBoundsAndRejectsBadTypes(): void
    {
        $plan = \pmssPlanDisplayParse(self::VALUES);
        $this->assertSame($plan, \pmssAccountResourcesPlanValidate($plan));
        foreach (['disk' => 100000000, 'ram' => 100000000, 'traffic' => 100000000,
            'cpuw' => 10000, 'iow' => 10000, 'threads' => 100000, 'bonus' => 1000] as $key => $bound) {
            $field = $key === 'bonus' ? 'pct' : 'plan';
            foreach ([0, 1, $bound, -1, $bound + 1, '1', 1.0, true, null, [], PHP_INT_MAX] as $value) {
                $candidate = $plan;
                $candidate[$key][$field] = $value;
                $expected = is_int($value) && $value >= 0 && $value <= $bound ? $candidate : null;
                $this->assertSame($expected, \pmssAccountResourcesPlanValidate($candidate), $key);
            }
            $candidate = $plan;
            unset($candidate[$key]);
            $this->assertSame(null, \pmssAccountResourcesPlanValidate($candidate));
            $candidate = $plan;
            $candidate[$key]['unexpected'] = 1;
            $this->assertSame(null, \pmssAccountResourcesPlanValidate($candidate));
        }
        foreach ([null, [], ['v' => 2] + $plan, $plan + ['unexpected' => 1], 'text', 1] as $value) {
            $this->assertSame(null, \pmssAccountResourcesPlanValidate($value));
        }
        foreach (['EUR', 'USD', 'GBP', 'JPY', 'CAD', 'eur', 'EURO', '<img>', "EUR\n", ''] as $currency) {
            $candidate = $plan + ['price' => ['cents' => 1250, 'currency' => $currency]];
            $this->assertSame(preg_match('/\A[A-Z]{3}\z/', $currency) === 1 ? $candidate : null,
                \pmssAccountResourcesPlanValidate($candidate));
        }
        foreach ([0, 1, 1000000000, 1000000001, -1, '1250', 1.0] as $cents) {
            $candidate = $plan + ['price' => ['cents' => $cents, 'currency' => 'EUR']];
            $this->assertSame(is_int($cents) && $cents >= 0 && $cents <= 1000000000 ? $candidate : null,
                \pmssAccountResourcesPlanValidate($candidate));
        }
    }

    public function testQuotaRowsMirrorTheLocalFrameUsedAndSoftColumns(): void
    {
        foreach ([['/dev/x 1955G 11T 12T 0', 1955 * 1073741824, 11 * 1099511627776],
            ['/dev/x 1955G* 11T 12T none', 1955 * 1073741824, 11 * 1099511627776],
            ["header\n/dev/mapper/long\n 1.5G 2T 3T 0", 1.5 * 1073741824, 2 * 1099511627776],
            ['/dev/x 0 0 0', 0, 0], ["\r\n /dev/x 1024K 2GiB 3GiB\r\n", 1048576, 2147483648],
        ] as [$raw, $used, $total]) {
            $this->assertSame(['used' => (float) $used, 'total' => (float) $total], \pmssAccountResourcesQuotaParse($raw));
        }
        foreach ([null, '', 'not quota', '/dev/x -1 2G 3G', '/dev/x 1Z 2G 3G',
            '/dev/x 1G bad 3G', '/dev/x 999999999999999999999E 2G 3G', "/dev/x 1G\0 2G 3G"] as $raw) {
            $this->assertSame([], \pmssAccountResourcesQuotaParse($raw));
        }
    }

    public function testSnapshotsAndRenderFailSoftAcrossPlanFileStates(): void
    {
        foreach (['valid', 'absent', 'invalid', 'oversized', 'symlink', 'directory'] as $kind) {
            $home = $this->pmssMakeUserHomeTree('pmss-resources-state-', 'www');
            $plan = \pmssPlanDisplayParse(self::VALUES);
            if ($kind === 'valid') $this->pmssWriteFile($home.'/.planDisplay', json_encode($plan));
            if ($kind === 'invalid') $this->pmssWriteFile($home.'/.planDisplay', 'a:1:{s:1:"v";i:1;}');
            if ($kind === 'oversized') $this->pmssWriteFile($home.'/.planDisplay', json_encode($plan).str_repeat(' ', 4096));
            if ($kind === 'symlink') {
                $this->pmssWriteFile($home.'/elsewhere', json_encode($plan));
                $this->pmssCreateSymlinkOrSkip($home.'/elsewhere', $home.'/.planDisplay');
            }
            if ($kind === 'directory') $this->pmssEnsureDir($home.'/.planDisplay');
            $this->pmssWriteFiles($home, ['.bonus' => '40', '.quota' => '/dev/x 900G 1800G 2000G',
                '.trafficLimit' => '2500', '.bonusTraffic' => '500', '.billingId' => '42',
                '.config/pmss-user.json' => json_encode(['ramMiB' => '1536', 'CPUWeight' => 150, 'IOWeight' => 150, 'cpuQuotaPercent' => '150'])]);
            $this->pmssWriteSerializedFixture($home.'/.trafficData', ['raw' => ['month' => 1024]]);
            $this->pmssWriteSerializedFixture($home.'/.resourceData', ['memory' => ['anon' => 1048576, 'current' => 2097152]]);
            $cwd = getcwd();
            chdir($home.'/www');
            try {
                $state = \pmssAccountResourcesStateRead(['status' => 'THROTTLED']);
                [, $html] = $this->pmssCaptureStdout(static function (): void { \pmssAccountResourcesRender(['status' => 'THROTTLED']); });
            } finally { chdir($cwd); }
            $this->assertSame($kind === 'valid' ? $plan : null, $state['plan'], $kind);
            $this->assertSame(150, $state['config']['cpuQuotaPercent']);
            $this->assertSame(1536, $state['config']['ramMiB']);
            $this->assertSame(42, $state['config']['billingServiceId']);
            $this->assertSame(1024.0, $state['trafficUsed']);
            $this->assertSame(1048576.0, $state['processBytes']);
            $this->assertStringContainsAllStrings(['Your resources', 'At limit', 'Buy extras', 'overflow-x: auto', 'grid-column: 1 / -1', 'tabular-nums'], $html);
        }
    }
}
