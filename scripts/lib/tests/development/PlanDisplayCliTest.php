<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once __DIR__.'/../../user/planDisplay.php';
require_once __DIR__.'/../../user/userConfigStore.php';

/** Backend payload and store-before-display contract; CLI probes intercept all host mutations. */
class PlanDisplayCliTest extends TestCase
{
    private const VALUES = ['disk=1000,500,1800', 'ram=1024,512', 'traffic=2000,500',
        'cpuw=100,50', 'iow=100,50', 'threads=100,50', 'bonus=30,30'];

    public function testValidPayloadsAndOptionalPrice(): void
    {
        foreach ([self::VALUES, array_reverse(self::VALUES), array_merge(self::VALUES, ['price=1250,EUR']),
            ['disk=0,0,0', 'ram=0,0', 'traffic=0,0', 'cpuw=0,0', 'iow=0,0', 'threads=0,0', 'bonus=0,0'],
            ['disk=100000000,100000000,100000000', 'ram=100000000,100000000', 'traffic=100000000,100000000',
                'cpuw=10000,10000', 'iow=10000,10000', 'threads=100000,100000', 'bonus=1000,1000', 'price=1000000000,USD'],
            array_replace(self::VALUES, [0 => 'disk=0001000,00500,01800']),
        ] as $values) {
            $parsed = \pmssPlanDisplayParse($values);
            $this->assertTrue(is_array($parsed));
            $this->assertSame(1, $parsed['v']);
            $this->assertSame(count($values) === 8, isset($parsed['price']));
            if ($values[0] === self::VALUES[0]) $this->assertSame(['plan' => 1000, 'extra' => 500, 'total' => 1800], $parsed['disk']);
        }
    }

    public function testMalformedPayloadsFailAtomically(): void
    {
        foreach (['other=1,2', 'disk=1,2,3', 'disk=-1,2,3', 'disk=1.5,2,3', 'disk=1e3,2,3',
            'disk=1,2', 'disk=100000001,0,0', 'ram=100000001,0', 'traffic=0,100000001',
            'cpuw=10001,0', 'iow=0,10001', 'threads=100001,0', 'bonus=1001,0', 'bonus=0,1001',
            'price=1000000001,EUR', 'price=1250,eur', 'price=1,EURO', 'price=1,<x>', 'price=1,EUR,USD',
            'disk=+1,2,3', 'disk= 1,2,3', 'disk='.str_repeat('9', 80).',0,0', "bonus=1,2\0", '', null,
        ] as $argument) {
            $this->assertSame(null, \pmssPlanDisplayParse(array_merge(self::VALUES, [$argument])), var_export($argument, true));
            // Replace a required key too: appended duplicates must not mask numeric-decoder failures.
            if (is_string($argument) && strpos($argument, '=') !== false) {
                $key = explode('=', $argument)[0];
                $values = array_values(array_filter(self::VALUES, static function ($value) use ($key): bool {
                    return strpos($value, $key.'=') !== 0;
                }));
                if ($argument !== 'disk=1,2,3') $this->assertSame(null, \pmssPlanDisplayParse(array_merge($values, [$argument])));
            }
        }
        foreach (array_keys(self::VALUES) as $index) {
            $values = self::VALUES;
            unset($values[$index]);
            $this->assertSame(null, \pmssPlanDisplayParse($values));
        }
        $this->assertSame(null, \pmssPlanDisplayParse(array_merge(self::VALUES, ['price=1,EUR', 'price=2,USD'])));
    }

    /** Evaluate only the CLI in a namespace; its real parser and injected store type stay global. */
    private function observe(array $case): array
    {
        $source = $this->pmssReadRepoFile('scripts/util/writePlanDisplay.php');
        $source = substr($source, strpos($source, '<?php') + 5);
        $source = str_replace('__DIR__', var_export($this->pmssRepoPath('scripts/util'), true), $source);
        $script = \PMSS\Testing\ProcessFixture\source('PlanDisplayCliFixture', ['observe']).<<<'PHP'
use \UserConfigStore;
define('PMSS_TEST_MODE', true);
function posix_geteuid() { return $GLOBALS['case']['uid'] ?? 0; }
function is_dir($path) { return $GLOBALS['case']['directory'] ?? true; }
function is_link($path) { return $GLOBALS['case']['link'] ?? false; }
function realpath($path) { return $GLOBALS['case']['real'] ?? $path; }
function pmssUserLog($user, $message) { $GLOBALS['logs'][] = $message; }
function pmssCliReturnWithStderr($message, $rc) { $GLOBALS['errors'][] = $message; return $rc; }
function pmssWriteManagedFile($path, $bytes, $owner, $group, $mode) {
    return observe(['display', $path, json_decode($bytes, true), $owner, $group, $mode], $GLOBALS['case']['display'] ?? true, 'display');
}
PHP;
        $script .= '$GLOBALS["case"] = '.var_export($case, true).'; $GLOBALS["events"] = []; $GLOBALS["logs"] = []; $GLOBALS["errors"] = [];'
            .'eval('.var_export('namespace PlanDisplayCliFixture; use \\UserConfigStore;'.$source, true).');'
            .'$store = new class extends \\UserConfigStore { public function setValue(string $user, string $key, $value): bool {'
            .' return observe(["store", $user, $key, $value], $GLOBALS["case"]["store"] ?? true, "store"); } };'
            .'$rc = pmssWritePlanDisplayCli('.var_export($case['argv'] ?? array_merge(['script', 'fixtur01'], self::VALUES), true).', $store);'
            .'echo json_encode([$rc, $GLOBALS["events"], $GLOBALS["logs"], $GLOBALS["errors"]]);';
        return $this->pmssRunInlinePhpJson($script);
    }

    public function testCliRefusesBeforeAnyWrite(): void
    {
        foreach ([[['argv' => []], 1], [['uid' => 1000], 6],
            [['argv' => array_merge(['script', '../bad'], self::VALUES)], 2],
            [['argv' => ['script', 'fixtur01', 'disk=bad']], 4], [['directory' => false], 5],
            [['link' => true], 5], [['real' => '/elsewhere'], 5], [['real' => false], 5],
        ] as [$case, $expected]) {
            $result = $this->observe($case);
            $this->pmssAssertArraySubsetSame([0 => $expected, 1 => []], $result);
            $this->assertSame(1, count($result[3]));
        }
    }

    public function testStoreFailureCannotPublishAndSuccessfulWritesStayOrdered(): void
    {
        foreach ([['store' => false], ['display' => false], [],
            ['argv' => array_merge(['script', ' FIXTUR01 '], self::VALUES)],
            ['argv' => array_merge(['script', 'fixtur01'], self::VALUES, ['price=1250,EUR'])],
        ] as $case) {
            [$rc, $events, $logs] = $this->observe($case);
            $this->assertSame(($case['store'] ?? true) && ($case['display'] ?? true) ? 0 : 7, $rc);
            $this->pmssAssertArraySubsetSame([0 => 'store', 2 => 'planDisplay'], $events[0]);
            $this->assertSame(($case['store'] ?? true) ? 2 : 1, count($events));
            if (!($case['store'] ?? true)) $this->assertStringContainsString('display copy not written', $logs[0]);
            else $this->assertSame(['display', '/home/fixtur01/.planDisplay', $events[0][3], 'root', 'fixtur01', 0640], $events[1]);
        }
    }

    public function testWholeRecordSetPreservesTheProvisionedSplit(): void
    {
        $this->assertTrue(in_array('planDisplay', \UserConfigStore::VALUE_KEYS, true));
        $store = new \UserConfigStore($this->pmssMakeTempDir('pmss-plan-store-').'/config');
        $base = ['ramMiB' => 512, 'rtorrentPort' => 5000, 'quota' => 5, 'quotaBurst' => 6];
        $this->assertTrue($store->set('fixtur01', $base));
        foreach ([self::VALUES, array_merge(self::VALUES, ['price=1250,EUR']),
            array_replace(self::VALUES, [6 => 'bonus=0,0']), array_replace(self::VALUES, [6 => 'bonus=1000,1000']),
            array_replace(self::VALUES, [0 => 'disk=0,0,0']),
        ] as $values) {
            $display = \pmssPlanDisplayParse($values);
            $this->assertTrue($store->setValue('fixtur01', 'planDisplay', $display));
            $this->assertTrue($store->set('fixtur01', $base + ['planDisplay' => ['v' => 99]]));
            $this->assertSame($display, $store->get('fixtur01')['planDisplay']);
        }
    }
}
