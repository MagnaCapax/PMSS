<?php
/** Verify FireQOS applied-cap evidence without reading policies or rebuilding network rules. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/network/fireqos.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

class NetworkFireqosAppliedEvidenceSafetyTest extends TestCase
{
    public function testNulAnywhereInPolicyCannotCertifyAppliedCaps(): void
    {
        $config = "# fixture\nclass group users\nclass fixtur01 ceil 25Mbit\nclass group end\n# trailing data\n";
        // Include comments and bytes after the first complete group, which parsing could ignore.
        foreach (\pmssTestingNulInsertions($config) as $offset => $corrupt) {
            $this->assertSame(null, \networkFireqosRenderedUserCaps($corrupt), 'NUL offset '.$offset);
        }
    }

    public function testValidTextKeepsWhitespaceGroupAndDuplicatePrecedence(): void
    {
        foreach ([
            ['', null],
            [" \t\r\n", null],
            ["class group users\nclass fixtur01\n", null],
            ["class group users\nclass group end\n", []],
            ["# fixture\r\n class group users \r\n class fixtur01 ceil 025Mbit \r\n class group end\r\n", ['fixtur01' => 25]],
            ["class group users\nclass fixtur01 ceil 25Mbit\nclass fixtur01\nclass group end\n", ['fixtur01' => null]],
            ["class group users\nclass fixtur01 ceil 0Mbit\nclass group end\nclass group users\nclass fixtur02\nclass group end", ['fixtur01' => 0]],
        ] as [$text, $expected]) {
            $this->assertSame($expected, \networkFireqosRenderedUserCaps($text));
        }
    }

    public function testMalformedReadsRemainUnknownBeforeAndAfterRebuild(): void
    {
        $script = $this->fixture().<<<'PHP'
$capture = \pmssTestingTextContainerCapture($valid, static function ($containers) use ($valid) {
    $values = array_merge([null, false, true, 0, 1, -1, 1.5, INF, NAN], array_values($containers));
    $rows = [];
    foreach ($values as $value) {
        $rows[] = [reconcileObserve([$value, $valid]), reconcileObserve([false, $value])];
    }
    return $rows;
});
echo json_encode($capture);
PHP;
        $this->assertSame([array_fill(0, 18, [$this->expected(true), $this->expected(false)]),
            true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    public function testCorruptTextUsesSameRebuildAndVerificationFallback(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (["\0".$valid, $valid."\0", "# ignored\0comment\n".$valid,
    str_replace('25Mbit', "25Mbit\0", $valid), '', " \t\r\n"] as $text) {
    $rows[] = [reconcileObserve([$text, $valid]), reconcileObserve([false, $text])];
}
$rows[] = reconcileObserve([$valid]);
echo json_encode($rows);
PHP;
        // String observations reach the decoder; neither corrupt observation may certify convergence.
        $rows = array_fill(0, 6, [$this->expected(true, true), $this->expected(false, false, true)]);
        $rows[] = ['', [['read', '/fixture/policy'], 'decode']];
        $this->assertSame($rows, $this->pmssRunInlinePhpJson($script));
    }

    private function expected(bool $verified, bool $firstText = false, bool $secondText = false): array
    {
        $events = [['read', '/fixture/policy']];
        if ($firstText) $events[] = 'decode';
        $events[] = ['exec', 'timeout --kill-after=30 300 /scripts/util/setupNetwork.php >> /var/log/pmss/setupNetwork.log 2>&1'];
        $events[] = ['read', '/fixture/policy'];
        if ($verified || $secondText) $events[] = 'decode';
        return ["FireQOS drift: fixtur01: added, users group missing or unreadable\nsetupNetwork exit 0\nverify "
            .($verified ? 'ok' : 'mismatch')."\n", $events];
    }

    /** Intercept scripts/lib/network/fireqosReconcile.php I/O; use the real fireqosRender.php decoder. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('FireqosAppliedEvidenceFixture', ['observe', 'operationObserve'])
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/network/fireqos.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/outputFixture.php'), true).';';
        $script .= <<<'PHP'
function pmssCommandPath($binary) { return '/fixture/fireqos'; }
function networkFireqosUserCaps($config, $users) { return ['fixtur01' => ['uid' => 1001, 'cap' => 25]]; }
function pmssResolvePathFromEnv($key, $default) { return '/fixture/policy'; }
function file_get_contents($path) { return observe(['read', $path], array_shift($GLOBALS['reads']), 'read'); }
function networkFireqosRenderedUserCaps(string $text): ?array {
    observe('decode');
    return \networkFireqosRenderedUserCaps($text);
}
function exec($command, &$output, &$rc) { observe(['exec', $command], null, 'exec'); $rc = 0; }
function pmssLogFormatTimestampedLine($message) { return $message."\n"; }
function reconcileObserve(array $reads): array {
    $GLOBALS['reads'] = $reads;
    [$captured, $events] = operationObserve('pmssTestingStdoutCapture',
        [__NAMESPACE__.'\\networkFireqosReconcile', [[], ['fixtur01']]]);
    return [$captured[1], $events];
}
set_error_handler(static function ($severity, $message) { throw new \ErrorException($message, 0, $severity); });
$valid = "class group users\nclass fixtur01 ceil 25Mbit\nclass group end\n";
PHP;
        return $script.\pmssTestingFunctionExports(['networkFireqosReconcile'], 'FireqosAppliedEvidenceFixture');
    }
}
