<?php
/** Lock scripts/lib/network/fireqosApply.php publication, activation bytes and retirement order. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/network/fireqos.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

class NetworkFireqosApplyCharacterizationTest extends TestCase
{
    private function apply(string $mode): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('FireqosApplyFixture', ['observe', 'operationObserve']);
        $script .= <<<'PHP'
$GLOBALS['mode'] = getenv('PMSS_TEST_FIREQOS_MODE');
function pmssResolvePathFromEnv($key, $default) { return $key === 'PMSS_FIREQOS_CONFIG_PATH' ? '/fixture/config/policy' : '/fixture/log/output'; }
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
PHP;
        $script .= \pmssTestingFunctionExport('networkApplyFireqos', 'FireqosApplyFixture');
        $script .= <<<'PHP'
[$captured, $events] = operationObserve('pmssTestingOperationSnapshot', [__NAMESPACE__.'\\networkApplyFireqos', ["POLICY\n"]]);
echo json_encode(array_merge($captured, [$events]));
PHP;
        return $this->pmssRunInlinePhpJson($script, ['PMSS_TEST_FIREQOS_MODE' => $mode]);
    }

    public function testEveryPublicationAndActivationBoundary(): void
    {
        $config = '/fixture/config/policy';
        $command = "fireqos start '/fixture/config/policy' >> '/fixture/log/output' 2>&1";
        $prefix = [['dir', '/fixture/config', 0755], ['dir', '/fixture/log', 0700],
            ['write', $config, "POLICY\n", 0644], ['binary', 'fireqos']];
        foreach (['config-dir', 'log-dir', 'write', 'missing', 'success', 'failed', 'rename', 'throw'] as $mode) {
            [$result, $error, $trace] = $this->apply($mode);
            $expected = array_slice($prefix, 0, ['config-dir' => 1, 'log-dir' => 2, 'write' => 3][$mode] ?? 4);
            if ($mode === 'missing') $expected[] = ['log', '[WARN] fireqos binary not found; shaping policy rendered but NOT applied'];
            if (in_array($mode, ['success', 'failed', 'rename', 'throw'], true)) $expected[] = ['exec', $command];
            if (in_array($mode, ['failed', 'rename'], true)) {
                $expected[] = ['append', '/fixture/log/output', 'STAMP fireqos start failed (rc=7)', FILE_APPEND];
                $expected[] = ['rename', $config, $config.'.failed'];
            }
            if ($mode === 'rename') $expected[] = ['unlink', $config];
            if ($mode === 'success') $expected[] = ['unlink', $config.'.failed'];
            $this->assertSame($expected, $trace, $mode);
            $this->assertSame($mode === 'throw' ? null : $mode === 'success', $result, $mode);
            $this->assertSame($mode === 'throw' ? ['RuntimeException', 'activation'] : null, $error, $mode);
        }
    }
}
