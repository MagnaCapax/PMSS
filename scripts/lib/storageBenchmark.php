<?php
/**
 * Shared execution helpers for the non-destructive storage benchmark CLI.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/runtime.php';
pmssRequireRelativeFiles(__DIR__, ['cli/optionParser.php', 'storageBenchmark/report.php', 'storageBenchmark/jobs.php', 'storageBenchmark/homeDeviceInspection.php', 'storageHealth/common.php']);
pmssRequireRelativeFiles(__DIR__.'/storageBenchmark', ['cli.php', 'file.php', 'device.php', 'fio.php']);

function storageBenchmarkAppendJsonLine(string $jsonLog, array $entry): void { if (!pmssJsonLineAppend($jsonLog, $entry)) storageBenchmarkFail("Error: failed to append JSON log entry: {$jsonLog}\n"); }
function storageBenchmarkEntryBase(string $runTs, string $label, string $runId): array { return ['timestamp' => $runTs, 'label' => $label ?: null, 'run_id' => $runId, 'run_ts' => $runTs]; }
function storageBenchmarkApplyRunResult(array $entry, array $res, string $fallbackError = 'unknown'): array { if ($res['ok']) $entry['metrics'] = $res['result']; else $entry['error'] = $res['error'] ?? $fallbackError; return $entry; }
/** Keep non-finite cached samples out of idle decisions and JSONL evidence. */
function storageBenchmarkIostatUtilPctRead(string $path): ?float
{
    $payload = pmssReadSerializedArrayFile($path);
    $util = $payload['diskUtil'] ?? null;
    if (!is_int($util) && !is_float($util) && !is_string($util)) return null;
    // Reject corrupt cached bytes before trim() can erase edge NULs.
    if (pmssFilesystemPathHasNulByte((string) $util)) return null;
    // Retain legacy scalar normalization, then check numeric-string overflow too.
    return pmssFiniteFloat(trim((string) $util));
}
/** Name the first md array that is resyncing, recovering, checking, repairing or reshaping. */
function storageBenchmarkMdSyncBusy(string $sysBlockRoot): ?string
{
    // Corrupt paths must retain the scan-failure result before glob() sees them.
    if (pmssFilesystemPathHasNulByte($sysBlockRoot)) return null;
    $files = glob(rtrim($sysBlockRoot, '/').'/md*/md/sync_action');
    // Only native discovery lists and intact paths may reach filesystem probes.
    if (!is_array($files)) return null;
    foreach ($files as $file) {
        if (!is_string($file) || $file === '' || pmssFilesystemPathHasNulByte($file)) continue;
        $raw = is_readable($file) === true ? file_get_contents($file) : false;
        // Require acquired text before byte checks or trim() can coerce corrupt metadata into an activity.
        if (!is_string($raw) || pmssFilesystemPathHasNulByte($raw)) continue;
        $action = trim($raw);
        if (in_array($action, ['resync', 'recover', 'check', 'repair', 'reshape'], true)) return basename(dirname($file, 2)).' '.$action;
    }
    return null;
}
/** Persist the shared idle evidence before either benchmark mode decides whether to abort (ADR 0273: no evidence is not idle). */
function storageBenchmarkIdlePreflight(string $jsonLog, array $base, string $targetDir, int $latencyLimit, int $utilLimit): bool
{
    $pre = $base + ['test' => 'preflight-idle', 'ok' => true];
    $pre['ioping_avg_ms'] = pmssIopingAverageMs($targetDir);
    if ($pre['ioping_avg_ms'] === null) { $pre['ok'] = false; $pre['warn'] = 'ioping returned no value'; }
    elseif ($pre['ioping_avg_ms'] > $latencyLimit) { $pre['ok'] = false; $pre['warn'] = 'ioping above threshold'; }
    $util = storageBenchmarkIostatUtilPctRead('/var/run/pmss/iostat'); if ($util !== null) { $pre['iostat_util_pct'] = $util; if ($util > $utilLimit) { $pre['ok'] = false; $pre['warn_util'] = 'iostat util high'; } }
    $mdBusy = storageBenchmarkMdSyncBusy(pmssEnvTrimmed('PMSS_STORAGE_BENCHMARK_SYS_BLOCK_ROOT', '/sys/block'));
    if ($mdBusy !== null) { $pre['ok'] = false; $pre['md_sync'] = $mdBusy; }
    storageBenchmarkAppendJsonLine($jsonLog, $pre);
    return $pre['ok'];
}
/** Read a command field, rejecting malformed raw bytes before trimming. */
function storageBenchmarkCommandFieldRead(string $command, bool $positiveInt = false): ?string
{
    $result = pmssCommandCapture($command, 30);
    // Require the capture contract before casts can turn corrupt observations into usable fields.
    if (!is_array($result) || ($result['rc'] ?? null) !== 0 || !is_string($result['stdout'] ?? null)) return null;
    // Ignored diagnostics must not hide corrupt capture bytes behind plausible stdout.
    // Retain the existing missing/null diagnostic fallback without converting other values.
    $stderr = $result['stderr'] ?? '';
    if (!is_string($stderr) || pmssFilesystemPathHasNulByte($stderr)) return null;
    $raw = $result['stdout'];
    $value = trim($raw);
    // Failed matching cannot certify an intact single-line command field.
    if (pmssFilesystemPathHasNulByte($raw)
        || $value === '' || preg_match('/[\r\n\0]/', $value) !== 0
        || ($positiveInt && (pmssUnsignedDecimalIntParse($value) ?? 0) <= 0)) {
        return null;
    }
    return $value;
}
