<?php
/** Hold the panel session record lock in a second process, so a test can watch a writer find it taken. */
namespace PMSS\Tests;

trait PanelSessionLockFixture
{
    private $panelLockProcess;
    private $panelLockPipes = [];

    /** Take the lock in a child PHP process and return once the child confirms it holds it. */
    private function panelSessionLockHold(string $lockPath): void
    {
        $script = $this->pmssMakeTempDir('pmss-panel-lock-').'/hold.php';
        file_put_contents($script, '<?php $h = fopen($argv[1], "c"); if (!flock($h, LOCK_EX)) exit(1); fwrite(STDOUT, "held\n"); fgets(STDIN);');
        $this->panelLockProcess = proc_open('exec '.escapeshellarg(PHP_BINARY).' '.escapeshellarg($script).' '.escapeshellarg($lockPath),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $this->panelLockPipes);
        $this->assertTrue(is_resource($this->panelLockProcess), 'the lock holder must start');
        stream_set_timeout($this->panelLockPipes[1], 10);
        $this->assertSame("held\n", fgets($this->panelLockPipes[1]), 'the holder must take the lock');
    }

    /** Let the holder go; its exit frees the lock. */
    private function panelSessionLockRelease(): void
    {
        if (!is_resource($this->panelLockProcess)) {
            return;
        }
        fclose($this->panelLockPipes[0]);
        fclose($this->panelLockPipes[1]);
        proc_close($this->panelLockProcess);
        $this->panelLockProcess = null;
    }
}
