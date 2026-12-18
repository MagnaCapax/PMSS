<?php
/** Verify native extraction evidence in scripts/lib/runtime/commandDiagnostics.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once __DIR__.'/../../testing/TextContainerTestCase.php';

class RuntimeForkDiagnosticsMatcherSafetyTest extends LibraryFixtureTestCase
{
    private const TOKENS = ['MemAvailable' => 'avail=1.0MiB', 'MemTotal' => 'total=2.0MiB',
        'SwapFree' => 'swap_free=0.0MiB', 'SwapTotal' => 'swap_total=4.0MiB',
        'Committed_AS' => 'committed=5.0MiB', 'CommitLimit' => 'commit_limit=6.0MiB',
        'max' => 'pids.events.max=3', 'oom' => 'mem.events.oom=0', 'oom_kill' => 'mem.events.oom_kill=2'];
    private const LOGS = [
        '[FORK] diag: kernel procs=n/a pid_max=n/a threads_max=n/a loadavg=n/a',
        '[FORK] diag: mem avail=1.0MiB total=2.0MiB swap_free=0.0MiB swap_total=4.0MiB committed=5.0MiB commit_limit=6.0MiB',
        '[FORK] diag: cgroup path=/ dir=/sys/fs/cgroup/ procs=2 pids=2/16 pids.events.max=3 mem=1.0MiB/2.0MiB mem.events.oom=0 mem.events.oom_kill=2',
    ];

    public function testMalformedMatchResultsCannotPublishPlausibleOrAbsentCaptures(): void
    {
        $rows = $this->observe(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['native', 'empty', 'missing'] as $captures) {
    foreach ([false, null, true, 0, -1, 2, 1.0, '1', '', [], [1], INF, NAN] as $evidence) {
        foreach ($targets as $target) $rows[] = [$target, collect($target, $evidence, $captures)];
    }
}
PHP)
        );
        foreach ($rows as [$target, $logs]) {
            $expected = array_map(static function ($line) use ($target) {
                return str_replace(' '.self::TOKENS[$target], '', $line);
            }, self::LOGS);
            $this->assertSame($expected, $logs, $target);
        }
    }

    public function testNativeSuccessPreservesZeroValuesOrderingAndExactText(): void
    {
        $rows = $this->observe(<<<'PHP'
echo json_encode(array_map(static function ($target) { return collect($target, 1); }, $targets));
PHP
        );
        $this->assertSame(array_fill(0, count(self::TOKENS), self::LOGS), $rows);
    }

    public function testNativeSuccessCannotAuthorizeMalformedCaptureShapes(): void
    {
        $rows = $this->observe(<<<'PHP'
set_error_handler(static function ($severity, $message) { throw new \ErrorException($message, 0, $severity); });
PHP
            ."\n".FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
// Even successful extraction must supply a text counter; preserve independent valid fields.
foreach ([null, false, 0, 1, 1.0, '', '12', [], [0 => 'match'], [1 => null],
    [1 => false], [1 => 12], [1 => 1.0], [1 => []], [1 => ['12']]] as $captures) {
    $GLOBALS['captureOverride'] = $captures;
    foreach ($targets as $target) $rows[] = [$target, collect($target, 1)];
}
PHP)
        );
        foreach ($rows as [$target, $logs]) {
            $expected = array_map(static function ($line) use ($target) {
                return str_replace(' '.self::TOKENS[$target], '', $line);
            }, self::LOGS);
            $this->assertSame($expected, $logs, $target);
        }
    }

    public function testContainersRemainUnconvertedAndBorrowedStreamsUnconsumed(): void
    {
        $this->assertSame([true, true, false, 0, 0, 0], $this->observe(TextContainerTestCase::pmssTextContainerSource('1', <<<'PHP'
    foreach ($containers as $evidence) foreach ($targets as $target) {
        $logs = collect($target, $evidence);
        foreach ($logs as $line) if (strpos($line, ' '.$GLOBALS['tokens'][$target]) !== false) return false;
    }
    // Neither the capture row nor its counter may convert containers or consume borrowed streams.
    foreach ($containers as $value) foreach ([$value, [1 => $value]] as $captures) foreach ($targets as $target) {
        $GLOBALS['captureOverride'] = $captures;
        foreach (collect($target, 1) as $line) if (strpos($line, ' '.$GLOBALS['tokens'][$target]) !== false) return false;
    }
    return ftell($stream) === 0;
PHP, ['$targets'])
        ));
    }

    public function testMatcherThrowablesRetainTheirIdentity(): void
    {
        $this->assertSame(array_fill(0, 2 * count(self::TOKENS), true), $this->observe(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([new \RuntimeException('match fault'), new \Error('match fault')] as $fault) foreach ($targets as $target) {
    try { collect($target, 1); $rows[] = false; }
    catch (\Throwable $caught) { $rows[] = $caught === $fault; }
}
PHP)
        ));
    }

    /** Keep native capture generation and all untargeted matches; intercept every host observation. */
    private function observe(string $script): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('ForkMatcherFixture', 'scripts/lib/runtime/commandDiagnostics.php',
            'require_once '.var_export(__DIR__.'/RuntimeForkDiagnosticsFixture.php', true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/matcherFixture.php'), true).';'
            .'$tokens = '.var_export(self::TOKENS, true).';$targets = array_keys($tokens);'.<<<'PHP'
function function_exists($name) { return false; }
function opendir($path) { return false; }
function is_dir($path) { return $path === '/sys/fs/cgroup/'; }
function is_readable($path) { return isset($GLOBALS['reads'][$path]); }
function file_get_contents($path, $includePath, $context, $offset, $length) { return $GLOBALS['reads'][$path]; }
function pmssCgroupSelfPath() { return '/'; }
function preg_match($pattern, $subject, &$matches) {
    $result = \preg_match($pattern, $subject, $matches);
    $target = $GLOBALS['target'];
    if (strpos($pattern, '/^'.$target.':') !== 0 && strpos($pattern, '/^'.$target.'\s+') !== 0) return $result;
    if (isset($GLOBALS['fault'])) throw $GLOBALS['fault'];
    if (array_key_exists('captureOverride', $GLOBALS)) { $matches = $GLOBALS['captureOverride']; return $GLOBALS['evidence']; }
    return \pmssTestingMatcherEvidence($GLOBALS['evidence'], $matches, $GLOBALS['captures']);
}
function collect($target, $evidence, $captures = 'native') {
    $GLOBALS['target'] = $target; $GLOBALS['evidence'] = $evidence; $GLOBALS['captures'] = $captures;
    $GLOBALS['reads'] = [
        '/proc/meminfo' => "CommitLimit: 6144 kB\nCommitted_AS: 5120 kB\nSwapTotal: 4096 kB\nSwapFree: 0 kB\nMemTotal: 2048 kB\nMemAvailable: 1024 kB\n",
        '/sys/fs/cgroup//cgroup.procs' => "1\n2\n", '/sys/fs/cgroup//pids.current' => '2',
        '/sys/fs/cgroup//pids.max' => '16', '/sys/fs/cgroup//pids.events' => "max 3\n",
        '/sys/fs/cgroup//memory.current' => '1048576', '/sys/fs/cgroup//memory.max' => '2097152',
        '/sys/fs/cgroup//memory.events' => "oom_kill 2\noom 0\n",
    ];
    return \pmssTestingForkDiagnosticsCapture(__NAMESPACE__.'\\pmssDumpForkDiagnostics', 'matcher-fixture');
}
PHP, ['values.php']).$script);
    }
}
