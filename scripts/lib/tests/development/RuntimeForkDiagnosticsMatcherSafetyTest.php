<?php
/** Verify native extraction evidence in scripts/lib/runtime/commandDiagnostics.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class RuntimeForkDiagnosticsMatcherSafetyTest extends TestCase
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
        $rows = $this->observe(<<<'PHP'
$rows = [];
foreach (['native', 'empty', 'missing'] as $captures) {
    foreach ([false, null, true, 0, -1, 2, 1.0, '1', '', [], [1], INF, NAN] as $evidence) {
        foreach ($targets as $target) $rows[] = [$target, collect($target, $evidence, $captures)];
    }
}
echo json_encode($rows);
PHP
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

    public function testContainersRemainUnconvertedAndBorrowedStreamsUnconsumed(): void
    {
        $this->assertSame([true, true, false, 0, 0, 0], $this->observe(<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('1', static function ($containers, $stream) use ($targets) {
    foreach ($containers as $evidence) foreach ($targets as $target) {
        $logs = collect($target, $evidence);
        foreach ($logs as $line) if (strpos($line, ' '.$GLOBALS['tokens'][$target]) !== false) return false;
    }
    return ftell($stream) === 0;
}));
PHP
        ));
    }

    public function testMatcherThrowablesRetainTheirIdentity(): void
    {
        $this->assertSame(array_fill(0, 2 * count(self::TOKENS), true), $this->observe(<<<'PHP'
$rows = [];
foreach ([new \RuntimeException('match fault'), new \Error('match fault')] as $fault) foreach ($targets as $target) {
    try { collect($target, 1); $rows[] = false; }
    catch (\Throwable $caught) { $rows[] = $caught === $fault; }
}
echo json_encode($rows);
PHP
        ));
    }

    /** Keep native capture generation and all untargeted matches; intercept every host observation. */
    private function observe(string $script): array
    {
        return $this->pmssRunInlinePhpJson('namespace ForkMatcherFixture;require_once '
            .var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'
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
    if ($GLOBALS['captures'] === 'empty') $matches = [];
    if ($GLOBALS['captures'] === 'missing') $matches = null;
    return $GLOBALS['evidence'];
}
function collect($target, $evidence, $captures = 'native') {
    unset($GLOBALS['PMSS_LAST_FORK_DIAG_AT'], $GLOBALS['PMSS_LAST_FORK_DIAG_CONTEXT']);
    $GLOBALS['target'] = $target; $GLOBALS['evidence'] = $evidence; $GLOBALS['captures'] = $captures;
    $GLOBALS['reads'] = [
        '/proc/meminfo' => "CommitLimit: 6144 kB\nCommitted_AS: 5120 kB\nSwapTotal: 4096 kB\nSwapFree: 0 kB\nMemTotal: 2048 kB\nMemAvailable: 1024 kB\n",
        '/sys/fs/cgroup//cgroup.procs' => "1\n2\n", '/sys/fs/cgroup//pids.current' => '2',
        '/sys/fs/cgroup//pids.max' => '16', '/sys/fs/cgroup//pids.events' => "max 3\n",
        '/sys/fs/cgroup//memory.current' => '1048576', '/sys/fs/cgroup//memory.max' => '2097152',
        '/sys/fs/cgroup//memory.events' => "oom_kill 2\noom 0\n",
    ];
    $logs = [];
    pmssDumpForkDiagnostics('matcher-fixture', static function ($line) use (&$logs) { $logs[] = $line; });
    return array_slice($logs, 1);
}
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/commandDiagnostics.php', 'ForkMatcherFixture', ['values.php'])
            .$script);
    }
}
