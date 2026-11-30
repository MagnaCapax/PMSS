<?php
/** Verify FireQOS dependency selections and missing-binary diagnostics. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class NetworkFireqosDependencyTest extends TestCase
{
    public function testBaselinesInstallIprangeExactlyOnce(): void
    {
        // Keep the experimental baseline ready without changing its promotion gate.
        foreach ([10, 11, 12, 13] as $version) {
            $path = 'scripts/lib/update/dpkg/selections-debian'.$version.'.txt';
            $this->assertSame(1, preg_match_all('/^iprange[\t ]+install\s*$/m', $this->pmssReadRepoFile($path)), $path);
        }
    }

    public function testMissingBinaryWarnsAndPreservesRenderedPolicy(): void
    {
        $root = $this->pmssMakeTempDir('pmss-fireqos-dependency-', 0700);
        $emptyPath = $this->pmssMakeTempDir('pmss-fireqos-empty-path-', 0700);
        // Capture logging in the child so the fixture cannot write operator logs.
        $script = <<<'PHP'
function logMessage(string $message, array $context = []): void { $GLOBALS['logs'][] = $message; }
PHP;
        $script .= 'require '.var_export($this->pmssRepoPath('scripts/lib/network/fireqos.php'), true).';';
        $script .= <<<'PHP'
putenv('PATH='.getenv('PMSS_TEST_EMPTY_PATH'));
$GLOBALS['logs'] = [];
$config = "interface eth0\nrate 1000\n";
$result = networkApplyFireqos($config);
echo json_encode(['result' => $result, 'logs' => $GLOBALS['logs'],
    'config' => file_get_contents(getenv('PMSS_FIREQOS_CONFIG_PATH'))]);
PHP;
        $result = $this->pmssRunInlinePhpJson($script, [
            'PMSS_TEST_MODE' => '1',
            'PMSS_TEST_EMPTY_PATH' => $emptyPath,
            'PMSS_FIREQOS_CONFIG_PATH' => $root.'/fireqos.conf',
            'PMSS_FIREQOS_LOG_PATH' => $root.'/fireqos.log',
        ]);

        $this->assertFalse($result['result']);
        $this->assertSame("interface eth0\nrate 1000\n", $result['config']);
        $this->assertSame(['[WARN] fireqos binary not found; shaping policy rendered but NOT applied'], $result['logs']);
    }
}
