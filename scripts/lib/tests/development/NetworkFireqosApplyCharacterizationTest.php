<?php
/** Lock scripts/lib/network/fireqosApply.php publication, activation bytes and retirement order. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/InputObservationTestCase.php';

class NetworkFireqosApplyCharacterizationTest extends InputObservationTestCase
{
    public function testEveryPublicationAndActivationBoundary(): void
    {
        $config = '/fixture/config/policy';
        $command = "fireqos start '/fixture/config/policy' >> '/fixture/log/output' 2>&1";
        $prefix = [['dir', '/fixture/config', 0755], ['dir', '/fixture/log', 0700],
            ['write', $config, "POLICY\n", 0640], ['binary', 'fireqos']];
        foreach (['config-dir', 'log-dir', 'write', 'missing', 'state-dir', 'unknown-state', 'success', 'failed', 'rename', 'throw'] as $mode) {
            $result = $this->pmssRunInlinePhpJson(
                $this->pmssObservationLibraryFixture('FireqosApplyFixture', 'scripts/lib/network/fireqosApply.php',
                '$GLOBALS["mode"] = '.var_export($mode, true).';'.<<<'PHP'
function pmssResolvePathFromEnv($key, $default) { return ['PMSS_FIREQOS_CONFIG_PATH' => '/fixture/config/policy', 'PMSS_FIREQOS_LOG_PATH' => '/fixture/log/output', 'PMSS_FIREQOS_STATE_DIR' => $GLOBALS['mode'] === 'unknown-state' ? '' : '/fixture/state'][$key]; }
function pmssEnsureSafeDir($path, $mode) { return observe(['mode', $path, $mode], $GLOBALS['mode'] !== 'state-dir', 'mode'); }
function pmssDirEnsureExists($path, $mode) {
    return observe(['dir', $path, $mode], $GLOBALS['mode'] !== ($mode === 0755 ? 'config-dir' : 'log-dir'), 'dir');
}
function pmssAtomicWriteFile($path, $bytes, $mode) { return observe(['write', $path, $bytes, $mode], $GLOBALS['mode'] !== 'write', 'write'); }
function pmssCommandPath($binary) { return observe(['binary', $binary], $GLOBALS['mode'] === 'missing' ? '' : '/fixture/fireqos', 'binary'); }
function logMessage($message) { observe(['log', $message], null, 'log'); }
function exec($command, &$output, &$rc) {
    observe(['exec', $command], null, 'exec');
    if ($GLOBALS['mode'] === 'throw') throw new \RuntimeException('activation');
    $rc = in_array($GLOBALS['mode'], ['failed', 'rename'], true) ? 7 : 0;
}
function pmssLogFormatTimestampedLine($message, $format, $separator) { return 'STAMP'.$separator.$message; }
function file_put_contents($path, $bytes, $flags) { return observe(['append', $path, $bytes, $flags], false, 'append'); }
function rename($from, $to) { return observe(['rename', $from, $to], $GLOBALS['mode'] !== 'rename', 'rename'); }
function unlink($path) { return observe(['unlink', $path], false, 'unlink'); }
PHP
                ).<<<'PHP'
[$captured, $events] = operationObserve('pmssTestingOperationSnapshot', [__NAMESPACE__.'\\networkApplyFireqos', ["POLICY\n"]]);
echo json_encode(array_merge($captured, [$events]));
PHP);
            $expected = array_slice($prefix, 0, ['config-dir' => 1, 'log-dir' => 2, 'write' => 3][$mode] ?? 4);
            if ($mode === 'missing') $expected[] = ['log', '[WARN] fireqos binary not found; shaping policy rendered but NOT applied'];
            // FireQOS's own copy of the policy is restricted before it is started; a refusal or an unknown location warns.
            if (in_array($mode, ['state-dir', 'success', 'failed', 'rename', 'throw'], true)) {
                $expected[] = ['mode', '/fixture/state', 0750];
                if ($mode === 'state-dir') $expected[] = ['log', '[WARN] Unable to restrict the FireQOS state folder: /fixture/state'];
                $expected[] = ['exec', $command];
            }
            if ($mode === 'unknown-state') {
                $expected[] = ['log', '[WARN] Unable to restrict the FireQOS state folder: unknown for /fixture/fireqos'];
                $expected[] = ['exec', $command];
            }
            if (in_array($mode, ['failed', 'rename'], true)) {
                $expected[] = ['append', '/fixture/log/output', 'STAMP fireqos start failed (rc=7)', FILE_APPEND];
                $expected[] = ['rename', $config, $config.'.failed'];
            }
            if ($mode === 'rename') $expected[] = ['unlink', $config];
            if (in_array($mode, ['state-dir', 'unknown-state', 'success'], true)) $expected[] = ['unlink', $config.'.failed'];
            $this->pmssAssertArraySubsetSame([2 => $expected, 0 => $mode === 'throw' ? null : in_array($mode, ['state-dir', 'unknown-state', 'success'], true),
                1 => $mode === 'throw' ? ['RuntimeException', 'activation'] : null], $result, $mode);
        }
    }
}
