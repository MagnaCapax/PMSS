<?php
/** Trace benchmark startup with deterministic clocks and intercepted validation, probes and jobs. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';

trait StorageBenchmarkStartupFixture
{
    /** Load both mode owners in one intercepted namespace; never run host storage operations. */
    private function startupObserve(array $cases): array
    {
        $script = 'namespace BenchmarkStartupFixture; require_once '
            .var_export(dirname(__DIR__, 2).'/storageBenchmark.php', true).';require_once '
            .var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';'.<<<'PHP'
function record(array $event, $result = null) {
    $GLOBALS['trace'][] = $event;
    if (($GLOBALS['case']['fail'] ?? null) === $event[0].':'.($event[1] ?? '')) {
        throw new \RuntimeException('injected failure');
    }
    return $result;
}
function pmssCliHelpUsageOptions(...$args) { return ''; }
function pmssParseCliTokensOrHelp($argv, $usage, $valueOptions) {
    $parsed = \pmssParseCliTokens($argv, $valueOptions);
    return \pmssCliHelpRequested($parsed, null) ? null : $parsed;
}
function storageBenchmarkRequireIntOption($parsed, $name, $default, $minimum, $label) {
    return record(['int', $name, $default, $minimum, $label], (int) ($parsed['options'][$name] ?? $default));
}
function storageBenchmarkRequireSizeBytes($name, $value, $minimum = 1, $label = 'positive size') {
    return record(['size', $name, $value, $minimum, $label], $name === '--size' ? 2097152 : 1048576);
}
function storageBenchmarkRequireJsonLogPath($path) { record(['log', $path]); }
function storageBenchmarkRequireTargetDir($path, $writable = true) {
    return record(['target', $path, $writable], rtrim($path, '/'));
}
function pmssCommandPath($name) { return record(['command', $name], ($GLOBALS['case']['fio'] ?? true) ? '/fixture/fio' : ''); }
function date($format) { return record(['clock', $format], $format === 'c' ? 'now' : 'stamp'); }
function random_bytes($count) { return record(['random', $count], str_repeat('a', $count)); }
function storageBenchmarkHomeDeviceResolve($target) {
    return record(['resolve', $target], $GLOBALS['case']['device'] ?? [
        'device' => '/dev/fixture0', 'size' => 1048576, 'mode' => 'home-device', 'ok' => true]);
}
function storageBenchmarkRequireCommandField($command, $label) {
    return record(['field', $command, $label], $label === 'filesystem type' ? 'ext4' : '/dev/fixture0');
}
function storageBenchmarkIdlePreflight(...$args) { return record(array_merge(['idle'], $args), $GLOBALS['case']['idle'] ?? true); }
function pmssCliReturnWithStderr($text, $rc = 1) { return record(['stderr', $text, $rc], $rc); }
function storageBenchmarkAppendJsonLine(...$args) { record(array_merge(['append'], $args)); }
function storageBenchmarkShowLast($path) { return record(['show-last', $path], 17); }
function storageBenchmarkRunFileTests(...$args) { return record(array_merge(['file'], $args), ['fixture summary']); }
function storageBenchmarkPrintFileSummary(...$args) { record(array_merge(['summary'], $args)); echo "file summary\n"; }
function storageBenchmarkRunDeviceTests(...$args) { record(array_merge(['members'], $args)); }
function storageBenchmarkFioJobsRun(...$args) {
    record(array_merge(['fio-jobs'], $args));
    foreach ($args[4] as $job) yield $job['name'] => [
        'ok' => true, 'result' => ['read_bw_MBps' => 12.5, 'read_iops' => 40.0]];
}
function storageBenchmarkDdTestRun(...$args) { return record(array_merge(['dd'], $args), []); }
PHP;
        // Intercept original mode controllers too when this lock runs against the baseline.
        $controllers = array_values(array_filter(get_defined_functions()['user'], static function (string $name): bool {
            return strpos($name, 'storagebenchmark') === 0
                && (substr($name, -4) === 'main' || $name === 'storagebenchmarkexecutionrun');
        }));
        // scripts/lib/storageBenchmark/jobs.php supplies the read jobs without loading probe implementations here.
        $script .= \pmssTestingFunctionExports(array_merge($controllers, ['storageBenchmarkHomeDeviceRunTests']), 'BenchmarkStartupFixture');
        $script .= '$cases = '.var_export($cases, true).';'.FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
set_error_handler(static function ($severity, $message) { throw new \ErrorException($message, 0, $severity); });
foreach ($cases as $case) {
    $GLOBALS['case'] = $case;
    $GLOBALS['trace'] = [];
    [[$rc, $error], $output] = \pmssTestingStdoutCapture('pmssTestingOperationMessageCapture', [static function () use ($case, &$argv) {
        $argv = array_merge(['storageBenchmark.php'], $case['args'] ?? []);
        return isset($case['direct']) ? storageBenchmarkHomeDeviceMain(\pmssParseCliTokens($argv), ...$case['direct'])
            : storageBenchmarkMain($argv);
    }, [], \RuntimeException::class]);
    $rows[] = [$rc, $output, $error, $GLOBALS['trace']];
}
restore_error_handler();
PHP);
        return $this->pmssRunInlinePhpJson($script);
    }
}
