<?php
/** Lock scripts/lib/network/fireqosApply.php publication, activation bytes and retirement order. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/network/fireqos.php';
require_once dirname(__DIR__, 2).'/testing/filesystem.php';

class NetworkFireqosApplyCharacterizationTest extends TestCase
{
    private function apply(string $mode): array
    {
        $script = 'namespace FireqosApplyFixture;';
        $script .= <<<'PHP'
$GLOBALS['mode'] = getenv('PMSS_TEST_FIREQOS_MODE');
$GLOBALS['trace'] = [];
function pmssResolvePathFromEnv($key, $default) { return $key === 'PMSS_FIREQOS_CONFIG_PATH' ? '/fixture/config/policy' : '/fixture/log/output'; }
function pmssDirEnsureExists($path, $mode) {
    $GLOBALS['trace'][] = ['dir', $path, $mode];
    return $GLOBALS['mode'] !== ($mode === 0755 ? 'config-dir' : 'log-dir');
}
function pmssAtomicWriteFile($path, $bytes, $mode) { $GLOBALS['trace'][] = ['write', $path, $bytes, $mode]; return $GLOBALS['mode'] !== 'write'; }
function pmssCommandPath($binary) { $GLOBALS['trace'][] = ['binary', $binary]; return $GLOBALS['mode'] === 'missing' ? '' : '/fixture/fireqos'; }
function logMessage($message) { $GLOBALS['trace'][] = ['log', $message]; }
function exec($command, &$output, &$rc) {
    $GLOBALS['trace'][] = ['exec', $command];
    if ($GLOBALS['mode'] === 'throw') throw new \RuntimeException('activation');
    $rc = in_array($GLOBALS['mode'], ['failed', 'rename'], true) ? 7 : 0;
}
function pmssLogFormatTimestampedLine($message, $format, $separator) { return 'STAMP'.$separator.$message; }
function file_put_contents($path, $bytes, $flags) { $GLOBALS['trace'][] = ['append', $path, $bytes, $flags]; return false; }
function rename($from, $to) { $GLOBALS['trace'][] = ['rename', $from, $to]; return $GLOBALS['mode'] !== 'rename'; }
function unlink($path) { $GLOBALS['trace'][] = ['unlink', $path]; return false; }
PHP;
        $script .= \pmssTestingFunctionExport('networkApplyFireqos', 'FireqosApplyFixture');
        $script .= <<<'PHP'
$error = null;
try { $result = networkApplyFireqos("POLICY\n"); }
catch (\Throwable $caught) { $result = null; $error = [get_class($caught), $caught->getMessage()]; }
echo json_encode([$result, $error, $GLOBALS['trace']]);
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
