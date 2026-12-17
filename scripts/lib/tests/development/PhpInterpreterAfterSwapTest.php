<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/agentDiagnostics.php';

/**
 * A PHP package swap during an update removes the interpreter the updater started with, and PHP_BINARY keeps naming it.
 * The updater's child commands and the diagnostics scripts must run the PHP that exists now: here that is a stub php on
 * PATH, and the interpreter running the test stands in for the removed one.
 */
final class PhpInterpreterAfterSwapTest extends TestCase
{
    private function stubPhp(): string
    {
        return $this->pmssMakeExecutableStub('php', "#!/bin/sh\nif [ \"\$1\" = '-r' ]; then exit 0; fi\necho \"stub-php:\$*\"\n", 'pmss-php-swap-');
    }

    public function testUpdaterChildCommandRunsThePhpThatExistsNow(): void
    {
        $bin = $this->stubPhp();
        $command = trim($this->pmssRunRepoInlinePhpRequire('scripts/lib/tests/common/updateBootstrapShim.php',
            'echo pmssBootstrapPhpCommand("/fixture dir/helper.php", ["--flag", "two words"]);', ['PATH' => $bin]));
        $this->assertSame(escapeshellarg($bin.'/php').' '.escapeshellarg('/fixture dir/helper.php').' '.escapeshellarg('--flag').' '.escapeshellarg('two words'), $command);
        $this->assertSame('stub-php:/fixture dir/helper.php --flag two words', trim($this->pmssExecShellCommand($command)['output']));
    }

    public function testDiagnosticsScriptsRunWithThePhpOnPath(): void
    {
        $bin = $this->stubPhp();
        $root = $this->pmssMakeTempDir('pmss-php-swap-root-');
        $this->pmssWriteFile($root.'/probe.php', '<?php echo "real-php";');
        $this->pmssWithPathPrefixedEnv($bin, ['PMSS_AGENT_DIAGNOSTICS_SCRIPT_ROOT' => $root], function () use ($root): void {
            $result = \pmssAgentDiagnosticsPhpScript('probe.php', ['an arg']);
            $this->assertSame(0, $result['rc']);
            $this->assertSame('stub-php:'.$root.'/probe.php an arg', trim($result['stdout']));
        });
    }
}
