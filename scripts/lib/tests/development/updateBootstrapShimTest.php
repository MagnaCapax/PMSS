<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class UpdateBootstrapShimTest extends TestCase
{
    public function testEntryPointSetsItsOwnUmaskBeforeRunning(): void
    {
        // Start the real entry point under tight and open umasks; unprivileged it stops at its root check, and a probe
        // loaded before it records the umask the process still holds at exit. Run as root it would start a real update.
        $this->assertTrue(function_exists('posix_geteuid') && posix_geteuid() !== 0, 'This test must run unprivileged: the entry point would otherwise run a real update');
        $dir = $this->pmssMakeTempDir('pmss-update-umask-');
        $probe = $this->pmssWriteFile($dir.'/probe.php', "<?php register_shutdown_function(function () { file_put_contents(getenv('PMSS_UMASK_PROBE'), sprintf('%04o', umask())); });\n");
        foreach (['077', '000'] as $inherited) {
            $record = $dir.'/umask-'.$inherited;
            $command = $this->pmssBuildArgvCommand([PHP_BINARY, '-d', 'auto_prepend_file='.$probe, $this->pmssRepoPath('scripts/update.php')]);
            $result = $this->pmssExecArgvCommand(['sh', '-c', 'umask '.$inherited.'; exec '.$command], ['PMSS_UMASK_PROBE' => $record]);
            $this->assertStringContainsString('must be run as root', $result['output'], 'The entry point ran up to its root check');
            $this->assertSame('0022', @file_get_contents($record), 'Inherited umask '.$inherited.' must not reach the updater');
        }
    }
}
