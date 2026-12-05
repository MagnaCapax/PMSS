<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class NetworkIptablesWriteSafetyTest extends TestCase
{
    public function testIncompleteWritesSkipRestoreAndRemoveTemporaryFile(): void
    {
        foreach (['false', 'zero', 'short'] as $mode) {
            $result = $this->applyFixture($mode);
            $this->pmssAssertArraySubsetSame([
                'result' => false, 'commands' => [], 'exception' => null, 'exists' => false,
                'logs' => ['unable to write iptables-restore temp file'],
            ], $result);
        }
    }

    public function testThrowablesPropagateUnchangedAfterCleanup(): void
    {
        foreach (['writeThrow', 'logThrow', 'commandThrow', 'commandError'] as $mode) {
            $result = $this->applyFixture($mode);
            $this->pmssAssertArraySubsetSame([
                'result' => null, 'sameThrowable' => true, 'exception' => $mode, 'exists' => false,
            ], $result);
            $this->assertSame(strpos($mode, 'command') === 0 ? 1 : 0, count($result['commands']));
        }
    }

    public function testCompleteWritesPreserveRulesCommandAndResult(): void
    {
        foreach (['success', 'commandFail'] as $mode) {
            $result = $this->applyFixture($mode);
            $this->pmssAssertArraySubsetSame([
                'result' => $mode === 'success', 'exception' => null, 'exists' => false, 'logs' => [],
                'permissions' => 0600,
            ], $result);
            $this->assertSame("*filter\n:INPUT ACCEPT [0:0]\n:FORWARD ACCEPT [0:0]\n:OUTPUT ACCEPT [0:0]\n".
                "-A OUTPUT -j ACCEPT\nCOMMIT\n*nat\n:PREROUTING ACCEPT [0:0]\n:INPUT ACCEPT [0:0]\n".
                ":OUTPUT ACCEPT [0:0]\n:POSTROUTING ACCEPT [0:0]\n-A POSTROUTING -j MASQUERADE\nCOMMIT\n",
                $result['bytes']);
            $this->assertSame([[sprintf('sh -c %s', escapeshellarg('iptables-restore < '.escapeshellarg($result['path']))),
                false, 'logMessage']], $result['commands']);
        }
    }

    public function testOutputReplacementFlushesAndRebuildsInOneNoflushCommit(): void
    {
        foreach (['success', 'commandFail'] as $mode) {
            $result = $this->applyFixture($mode, 'output');
            $this->pmssAssertArraySubsetSame([
                'result' => $mode === 'success', 'exists' => false, 'logs' => [],
            ], $result);
            // No chain declarations: they would reset other chains' policies and counters.
            $this->assertSame("*filter\n-F OUTPUT\n-A OUTPUT -d 127.0.0.0/8 -j ACCEPT\n".
                "-A OUTPUT ! -d 10.0.0.0/8 -m owner --uid-owner 1001 -j MARK --set-mark 1001\nCOMMIT\n", $result['bytes']);
            $this->assertSame([[sprintf('sh -c %s', escapeshellarg('iptables-restore -w 30 --noflush < '.escapeshellarg($result['path']))),
                false, 'logMessage']], $result['commands']);
        }
        $result = $this->applyFixture('false', 'output');
        $this->pmssAssertArraySubsetSame(['result' => false, 'commands' => [], 'exists' => false], $result);
    }

    private function applyFixture(string $mode, string $target = 'all'): array
    {
        // Namespace stubs isolate the system boundary; temporary files and cleanup are real.
        $script = 'namespace IptablesWriteFixture; require_once '.var_export(dirname(__DIR__, 2).'/testing/filesystem.php', true).';'.<<<'PHP'
use function pmssTestingOperationCapture;
function pmssCreatePrivateTempFile($prefix) {
    return $GLOBALS['path'] = \pmssCreatePrivateTempFile($prefix);
}
function file_put_contents($path, $data, $flags = 0) {
    $mode = $GLOBALS['mode'];
    if ($path !== $GLOBALS['path']) {
        $GLOBALS['logs'][] = substr($data, strpos($data, 'ERROR ') + 6, -1);
        if ($mode === 'logThrow') throw $GLOBALS['throwable'];
        return strlen($data);
    }
    if ($mode === 'writeThrow') throw $GLOBALS['throwable'];
    if ($mode === 'false' || $mode === 'logThrow') return false;
    if ($mode === 'zero') return 0;
    return \file_put_contents($path, $mode === 'short' ? substr($data, 0, -1) : $data, $flags);
}
function runCommand($command, $verbose, $logger) {
    $GLOBALS['commands'][] = [$command, $verbose, $logger];
    $GLOBALS['bytes'] = \file_get_contents($GLOBALS['path']);
    $GLOBALS['permissions'] = fileperms($GLOBALS['path']) & 0777;
    if (strpos($GLOBALS['mode'], 'command') === 0 && $GLOBALS['mode'] !== 'commandFail') {
        throw $GLOBALS['throwable'];
    }
    return $GLOBALS['mode'] === 'commandFail' ? 7 : 0;
}
PHP;
        $script .= $this->pmssInlinePhpFileWriteCompleteShim();
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/network/iptables.php', 'IptablesWriteFixture', ['restoreRules.php']);
        $script .= <<<'PHP'
$GLOBALS['mode'] = getenv('PMSS_TEST_IPTABLES_WRITE');
$GLOBALS['throwable'] = $GLOBALS['mode'] === 'commandError'
    ? new \Error($GLOBALS['mode']) : new \RuntimeException($GLOBALS['mode']);
$GLOBALS['path'] = null;
$GLOBALS['commands'] = $GLOBALS['logs'] = [];
$GLOBALS['bytes'] = $GLOBALS['permissions'] = null;
$output = getenv('PMSS_TEST_IPTABLES_TARGET') === 'output';
[$result, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\'.($output
    ? 'networkReplaceOutputRulesAtomically' : 'networkApplyIptablesAtomically'), $output
    ? [['-A OUTPUT -d 127.0.0.0/8 -j ACCEPT', '-A OUTPUT ! -d 10.0.0.0/8 -m owner --uid-owner 1001 -j MARK --set-mark 1001']]
    : [['-A OUTPUT -j ACCEPT'], ['-A POSTROUTING -j MASQUERADE']]);
clearstatcache();
echo json_encode(['result' => $result, 'exception' => $caught === null ? null : $caught->getMessage(),
    'sameThrowable' => $caught === $GLOBALS['throwable'],
    'path' => $GLOBALS['path'], 'exists' => file_exists($GLOBALS['path']), 'logs' => $GLOBALS['logs'],
    'commands' => $GLOBALS['commands'], 'bytes' => $GLOBALS['bytes'], 'permissions' => $GLOBALS['permissions']]);
// Keep the fixture hermetic even if a regression leaks its temporary file.
@unlink($GLOBALS['path']);
PHP;
        return $this->pmssRunInlinePhpJson($script, ['PMSS_TEST_IPTABLES_WRITE' => $mode, 'PMSS_TEST_IPTABLES_TARGET' => $target]);
    }
}
