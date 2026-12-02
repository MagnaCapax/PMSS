<?php
/** Verify mdadm sysfs root refusals and valid I/O contracts without host reads or writes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';
require_once dirname(__DIR__, 2).'/mdadmCheckarray.php';

class MdadmCheckarrayRootInputSafetyTest extends TestCase
{
    public function testUnusableRootsKeepMdstatFallbackWithoutAnySysfsIo(): void
    {
        $cases = $expected = [];
        foreach (['', "\0", "\0/fixture/sys", "/fixture/sy\0s", "/fixture/sys\0", "/fixture/sys\0ignored"] as $root) {
            foreach (['[2/2] [UU]' => false, '[2/1] [U_]' => true, '' => null] as $detail => $state) {
                $cases[] = ['root' => $root, 'detail' => $detail];
                $expected[] = [$state, false, []];
            }
        }
        // The intercepted read would report healthy and the write would succeed if reached.
        $this->assertSame($expected, $this->observe($cases));
    }

    public function testValidRootsRetainPathsSysfsPrecedenceAndIdlePayload(): void
    {
        $cases = $expected = [];
        foreach (['/sys/block', '/fixture/sys/block/', 'relative/sys', '0', '/'] as $root) {
            foreach (['md0', 'md12'] as $array) {
                foreach ([["0\n", '[2/1] [U_]', false], [" 002\r\n", '[2/2] [UU]', true],
                    [false, '[2/1] [U_]', true], ['garbage', '', null]] as [$raw, $detail, $state]) {
                    $cases[] = ['root' => $root, 'array' => $array, 'raw' => $raw, 'detail' => $detail];
                    $path = rtrim($root, '/').'/'.$array.'/md/';
                    $expected[] = [$state, true, [
                        ['read', $path.'degraded'], ['exists', $path.'sync_action'],
                        ['write', $path.'sync_action', "idle\n"],
                    ]];
                }
            }
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    public function testInvalidArrayNamesStillRefuseSysfsIoWithAValidRoot(): void
    {
        $cases = $expected = [];
        foreach (['', 'md', 'md/0', '--all', "md0\n", "md0\0"] as $array) {
            $cases[] = ['root' => '/fixture/sys', 'array' => $array, 'detail' => '[2/1] [U_]'];
            $expected[] = [true, false, []];
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    public function testValidRootsKeepIdleExistenceAndWriteFailures(): void
    {
        $path = '/fixture/sys/md0/md/';
        $this->assertSame([
            [false, false, [['read', $path.'degraded'], ['exists', $path.'sync_action']]],
            [false, false, [['read', $path.'degraded'], ['exists', $path.'sync_action'],
                ['write', $path.'sync_action', "idle\n"]]],
        ], $this->observe([
            ['root' => '/fixture/sys', 'exists' => false],
            ['root' => '/fixture/sys', 'write' => false],
        ]));
    }

    /** Intercept scripts/lib/mdadmCheckarray/plan.php and scripts/lib/mdadmCheckarray/command.php I/O. */
    private function observe(array $cases): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('MdadmCheckarrayRootInputFixture', ['observe']).<<<'PHP'
function file_get_contents($path) {
    return observe(['read', $path], $GLOBALS['case']['raw'] ?? "0\n", 'read');
}
function file_exists($path) {
    return observe(['exists', $path], $GLOBALS['case']['exists'] ?? true, 'exists');
}
function pmssFileWriteComplete($path, $bytes) {
    return observe(['write', $path, $bytes], $GLOBALS['case']['write'] ?? true, 'write');
}
PHP;
        // Export the real helpers so only filesystem effects are substituted.
        $script .= \pmssTestingFunctionExports(['pmssFilesystemPathHasNulByte', 'pmssUnsignedDecimalIntParse', 'pmssUnsignedDecimalIntFieldsParse',
            'pmssStorageHealthRaidDetailDegradedState', 'pmssMdadmCheckarrayArrayNameIsSafe',
            'pmssMdadmCheckarrayEntryDegradedState', 'pmssMdadmCheckarrayRequestIdle'], 'MdadmCheckarrayRootInputFixture');
        $script .= '$cases = '.var_export($cases, true).';';
        $script .= <<<'PHP'
$rows = [];
foreach ($cases as $case) {
    $GLOBALS['case'] = $case;
    $GLOBALS['events'] = [];
    $array = $case['array'] ?? 'md0';
    $state = pmssMdadmCheckarrayEntryDegradedState(['array' => $array, 'detail' => $case['detail'] ?? ''], $case['root']);
    $idle = pmssMdadmCheckarrayRequestIdle($array, $case['root']);
    $rows[] = [$state, $idle, $GLOBALS['events']];
}
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }
}
