<?php
/** Verify the rTorrent executor's open-file limit and its inheritance by private children. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

final class RtorrentExecutorOpenFileLimitTest extends TestCase
{
    private function limitFunction(): string
    {
        $source = $this->pmssReadRepoFile('etc/skel/.rtorrentExecute.php');
        $start = strpos($source, 'function pmssRtorrentExecutorOpenFileLimit(): void');
        $end = strpos($source, '// Remember this version');
        $this->assertTrue($start !== false && $end !== false && $end > $start);
        // Load only the production function, never the supervisor loop or session cleanup.
        return substr($source, $start, $end - $start);
    }

    public function testChildInheritsRaisedSoftLimitAndUnchangedHardLimit(): void
    {
        $script = 'namespace PMSS\\ExecutorLimitFixture; '
            .'function writeLog($message) { $GLOBALS["logs"][] = $message; }'
            .$this->limitFunction()."\n"
            .'$before = posix_getrlimit(); pmssRtorrentExecutorOpenFileLimit();'
            .'$command = '.var_export(PHP_BINARY, true).' . " -r " . escapeshellarg("echo json_encode(posix_getrlimit());");'
            .'$process = proc_open($command, [1 => ["pipe", "w"]], $pipes);'
            .'$child = json_decode(stream_get_contents($pipes[1]), true); fclose($pipes[1]);'
            .'echo json_encode([$before, $child, $GLOBALS["logs"], proc_close($process)]);';
        // Limits are changed only in a private shell and inherited processes, never the test runner.
        foreach (['ulimit -Sn 1024', 'ulimit -Sn 1024 && ulimit -Hn 2048'] as $setup) {
            $run = $this->pmssExecShellCommand('sh -c '.escapeshellarg($setup
                .' && exec '.$this->pmssBuildInlinePhpCommand($script)));
            $this->assertSame(0, $run['rc']);
            [$before, $child, $logs, $rc] = $this->pmssDecodeJsonArray(implode("\n", $run['lines']));
            $hard = $before['hard openfiles'];
            $target = $hard === 'unlimited' ? 65535 : min((int) $hard, 65535);
            $this->assertSame(1024, $before['soft openfiles']);
            $this->assertSame($target, $child['soft openfiles']);
            $this->assertSame($hard, $child['hard openfiles']);
            $this->assertSame(0, $rc);
            $this->assertSame(['open-file limit '.($target > 1024 ? 'raised' : 'unchanged')
                .' (soft='.$target.'; hard='.$hard.')'], $logs);
        }
    }

    public function testMissingSetterLeavesNativeLimitsUnchanged(): void
    {
        $script = 'namespace PMSS\\ExecutorLimitFixture; '
            .'function writeLog($message) { $GLOBALS["logs"][] = $message; }'
            .$this->limitFunction()."\n"
            .'$before = posix_getrlimit(); pmssRtorrentExecutorOpenFileLimit();'
            .'echo json_encode([$before, posix_getrlimit(), $GLOBALS["logs"]]);';
        $command = $this->pmssBuildArgvCommand([PHP_BINARY, '-d', 'disable_functions=posix_setrlimit', '-r', $script]);
        $run = $this->pmssExecShellCommand('sh -c '.escapeshellarg('ulimit -Sn 1024 && exec '.$command));
        $this->assertSame(0, $run['rc']);
        [$before, $after, $logs] = $this->pmssDecodeJsonArray($run['output']);
        $this->assertSame($before, $after);
        $this->assertSame(['open-file limit functions missing (soft='.$before['soft openfiles']
            .'; hard='.$before['hard openfiles'].')'], $logs);
    }

    public function testLimitBranchesPreserveHardLimitAndLogExactlyOnce(): void
    {
        $shims = <<<'PHP'
namespace PMSS\ExecutorLimitFixture;
function function_exists($name) { return $name !== ($GLOBALS['missing'] ?? ''); }
function posix_getrlimit() { return $GLOBALS['limits']; }
function posix_setrlimit($resource, $soft, $hard) {
    $GLOBALS['calls'][] = [$resource, $soft, $hard];
    if (!$GLOBALS['success']) trigger_error('fixture setter failed', E_USER_WARNING);
    return $GLOBALS['success'];
}
function writeLog($message) { $GLOBALS['logs'][] = $message; }
PHP;
        // Infinite and already-sufficient limits must never reach the setter.
        $cases = [
            [1024, 1048576, '', true, 65535, 'raised'],
            [1024, 4096, '', true, 4096, 'raised'],
            [1024, 'unlimited', '', true, 65535, 'raised'],
            [65535, 1048576, '', true, 65535, 'unchanged'],
            [131072, 1048576, '', true, 131072, 'unchanged'],
            ['unlimited', 'unlimited', '', true, 'unlimited', 'unchanged'],
            [1024, 1024, '', true, 1024, 'unchanged'],
            [1024, 1048576, '', false, 1024, 'setter failed'],
            [1024, 1048576, 'posix_setrlimit', true, 1024, 'functions missing'],
            ['unknown', 'unknown', 'posix_getrlimit', true, 'unknown', 'functions missing'],
            ['unknown', 'unknown', '', true, 'unknown', 'read failed'],
        ];
        foreach ($cases as [$soft, $hard, $missing, $success, $expected, $reason]) {
            $limits = $soft === 'unknown' ? false : ['soft openfiles' => $soft, 'hard openfiles' => $hard];
            $script = $shims.$this->limitFunction()."\n"
                .'$GLOBALS["limits"] = '.var_export($limits, true).';'
                .'$GLOBALS["missing"] = '.var_export($missing, true).';'
                .'$GLOBALS["success"] = '.var_export($success, true).'; $GLOBALS["calls"] = [];'
                .'$warnings = []; error_reporting(E_ALL); set_error_handler(static function ($severity) use (&$warnings) {'
                .'$warnings[] = (bool) (error_reporting() & $severity); return true; });'
                .'pmssRtorrentExecutorOpenFileLimit(); echo json_encode([$GLOBALS["calls"], $GLOBALS["logs"], $warnings]);';
            [$calls, $logs, $warnings] = $this->pmssRunInlinePhpJson($script);
            $called = in_array($reason, ['raised', 'setter failed'], true);
            $target = $hard === 'unlimited' ? 65535 : min((int) $hard, 65535);
            $this->assertSame($called ? [[POSIX_RLIMIT_NOFILE, $target,
                $hard === 'unlimited' ? POSIX_RLIMIT_INFINITY : (int) $hard]] : [], $calls);
            $this->assertSame(['open-file limit '.$reason.' (soft='.$expected.'; hard='.$hard.')'], $logs);
            $this->assertSame($reason === 'setter failed' ? [true] : [], $warnings);
        }
    }

    public function testLimitSetupRunsOnceBetweenLockAndFirstChild(): void
    {
        $source = $this->pmssReadRepoFile('etc/skel/.rtorrentExecute.php');
        $this->assertOrderedStrings(['flock($lockHandle, LOCK_EX | LOCK_NB)',
            'pmssRtorrentExecutorOpenFileLimit();', 'while (true)', "proc_open('exec '"], $source);
        $this->assertSame(1, substr_count($source, 'pmssRtorrentExecutorOpenFileLimit();'));
        $this->assertStringNotContainsString('@posix_', $source);
    }

    public function testShippedHandleBudgetFitsBelowExecutorTarget(): void
    {
        $template = $this->pmssReadRepoFile('etc/seedbox/config/template.rtorrent.rc');
        $this->assertSame(3, preg_match_all('/^network\.(?:max_open_(?:files|sockets)|http\.max_open)\.set\s*=\s*(\d+)\s*$/m',
            $template, $caps));
        $this->assertSame(1, preg_match('/\$target = .*?\? (\d+) : min\(\(int\) \$hard, (\d+)\);/',
            $this->limitFunction(), $target));
        $this->assertSame($target[1], $target[2]);
        $this->assertTrue(array_sum(array_map('intval', $caps[1])) < (int) $target[1]);
    }
}
