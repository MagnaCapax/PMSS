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
        $command = $this->pmssBuildArgvCommand([PHP_BINARY, '-d', 'disable_functions=posix_setrlimit', '-r', 'namespace PMSS\\ExecutorLimitFixture; '
            .'function writeLog($message) { $GLOBALS["logs"][] = $message; }'
            .$this->limitFunction()."\n"
            .'$before = posix_getrlimit(); pmssRtorrentExecutorOpenFileLimit();'
            .'echo json_encode([$before, posix_getrlimit(), $GLOBALS["logs"]]);']);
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
            [$calls, $logs, $warnings] = $this->pmssRunInlinePhpJson($shims.$this->limitFunction()."\n"
                .'$GLOBALS["limits"] = '.var_export($limits, true).';'
                .'$GLOBALS["missing"] = '.var_export($missing, true).';'
                .'$GLOBALS["success"] = '.var_export($success, true).'; $GLOBALS["calls"] = [];'
                .'$warnings = []; error_reporting(E_ALL); set_error_handler(static function ($severity) use (&$warnings) {'
                .'$warnings[] = (bool) (error_reporting() & $severity); return true; });'
                .'pmssRtorrentExecutorOpenFileLimit(); echo json_encode([$GLOBALS["calls"], $GLOBALS["logs"], $warnings]);');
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
        // Run the supervisor unchanged with its lock, limits and child starts recorded; it stops when the second child has exited.
        $source = $this->pmssReadRepoFile('etc/skel/.rtorrentExecute.php');
        $source = preg_replace('/^require_once [^\n]+;\n/m', '', substr($source, strpos($source, '<?php') + 5));
        $events = $this->pmssRunInlinePhpJson('namespace PMSS\\ExecutorRunFixture; $GLOBALS["events"] = [];'.<<<'FIXTURE'
class Stop extends \Exception {}
function ev(string $kind, ...$data): void { $GLOBALS['events'][] = array_merge([$kind], $data); }
function writeLog($message) {}
function fopen($file, $mode) { return \fopen('php://memory', 'r'); }
function fclose($handle) { return true; }
function flock($handle, $operation) { ev('lock'); return true; }
function posix_getrlimit() { return ['soft openfiles' => 1024, 'hard openfiles' => 'unlimited']; }
function posix_setrlimit($resource, $soft, $hard) { ev('limit', $soft); return true; }
function sleep($seconds) {
    ev('sleep');
    if (count(array_filter($GLOBALS['events'], static function ($event) { return $event[0] === 'start'; })) >= 2) throw new Stop();
    return 0;
}
function file_exists($path) { return false; }
function is_file($path) { return false; }
function file_put_contents($path, $data) { return strlen($data); }
function system($command) { ev('system', $command); return ''; }
function proc_open($command, $descriptors, &$pipes) { ev('start', $command); return false; }
FIXTURE
            .'try { eval('.var_export('namespace PMSS\\ExecutorRunFixture;'.$source, true).'); } catch (Stop $stop) {} echo json_encode($GLOBALS["events"]);');
        $kinds = array_column($events, 0);
        // One lock, then the limit raised once (to 65535 under an unlimited hard limit), then the children: never once per child.
        $this->assertSame(['lock', 'limit'], array_slice($kinds, 0, 2), implode(' ', $kinds));
        $this->assertSame([['limit', 65535]], array_values(array_filter($events, static function (array $event): bool { return $event[0] === 'limit'; })));
        $this->assertSame(2, count(array_keys($kinds, 'start', true)), implode(' ', $kinds));
        $this->assertTrue(array_search('limit', $kinds, true) < array_search('start', $kinds, true));
    }

    /** The three handle caps rtorrent ships with add up to less than the open-file limit the executor asks for. */
    public function testShippedHandleBudgetFitsBelowExecutorTarget(): void
    {
        $template = $this->pmssReadRepoFile('etc/seedbox/config/template.rtorrent.rc');
        $this->assertSame(3, preg_match_all('/^network\.(?:max_open_(?:files|sockets)|http\.max_open)\.set\s*=\s*(\d+)\s*$/m',
            $template, $caps));
        // The executor is run with no hard limit in the way and asked what soft limit it sets.
        $asked = json_decode($this->pmssRunInlinePhp('namespace PMSS\\ExecutorLimitFixture; '
            .'function posix_getrlimit() { return ["soft openfiles" => 1024, "hard openfiles" => "unlimited"]; }'
            .'function posix_setrlimit($resource, $soft, $hard) { $GLOBALS["asked"] = $soft; return true; }'
            .'function writeLog($message) {}'.$this->limitFunction()."\n"
            .'pmssRtorrentExecutorOpenFileLimit(); echo json_encode($GLOBALS["asked"] ?? null);'), true);
        $this->assertTrue(is_int($asked) && $asked > 0, 'the executor must ask for a soft limit');
        $this->assertTrue(array_sum(array_map('intval', $caps[1])) < $asked);
    }
}
