<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/**
 * The wedged-daemon block in docs/docker-help.md runs in a customer's shell, so its commands are the whole safety story:
 * every signal must name the account's own user id or the children of its own containerd-shim processes, a killed daemon
 * must be followed by stopping the containers it left behind (they keep their database locks), and a new daemon the
 * watchdog already started must never lose its containers to the cleanup. The commands run here against recorded stubs.
 */
class DockerHelpWedgedDaemonRecipeTest extends TestCase
{
    private function recipe(): string
    {
        $docs = $this->pmssReadRepoFile('docs/docker-help.md');
        $this->assertSame(1, preg_match('/```bash\n(\(\n# 1\. Ask the daemon to stop.*?\n\))\n```/s', $docs, $match), 'recipe block not found');
        return $match[1]."\n";
    }

    /** Run the documented block with stubbed process tools for one scenario; returns the recorded calls, one per line. */
    private function runRecipe(string $scenario): string
    {
        $dir = $this->pmssMakeTempDir('pmss-docker-help-');
        $this->pmssWriteFile($dir.'/block.sh', $this->recipe());
        $harness = <<<'BASH'
#!/usr/bin/env bash
log=$1
scenario=$2
id() { echo 1000; }
sleep() { echo "sleep $*" >>"$log"; }
pgrep() {
    case "$*" in
        *"dockerd|rootlesskit") builtin echo "111 222" ;;
        *" dockerd") [ "$scenario" = newdaemon ] ;;
        *" containerd-shim") if [ "$scenario" = newdaemon ]; then builtin echo "555"; elif [ "$scenario" = wedged ] || [ "$scenario" = reused ]; then builtin echo "333,444"; fi ;;
    esac
}
ps() {
    # ps -o comm= -p PID: a daemon that exited prints nothing, a reused pid prints another program.
    [ "$scenario" = wedged ] || [ "$scenario" = reused ] || return 1
    if [ "$scenario" = reused ] && [ "$4" = 111 ]; then builtin echo bash; return 0; fi
    if [ "$4" = 111 ]; then builtin echo dockerd; else builtin echo rootlesskit; fi
}
pkill() { builtin echo "pkill $*" >>"$log"; }
kill() { builtin echo "kill $*" >>"$log"; }
source "$3"
BASH;
        $this->pmssWriteExecutableFile($dir.'/run.sh', $harness."\n");
        $result = $this->pmssExecShellCommand(escapeshellarg($dir.'/run.sh').' '.escapeshellarg($dir.'/log').' '.escapeshellarg($scenario).' '.escapeshellarg($dir.'/block.sh'));
        $this->assertSame(0, $result['rc'], $result['output']);
        return is_file($dir.'/log') ? file_get_contents($dir.'/log') : '';
    }

    private function assertInOrder(array $needles, string $haystack): void
    {
        $offset = 0;
        foreach ($needles as $needle) {
            $position = strpos($haystack, $needle, $offset);
            $this->assertTrue($position !== false, 'Missing in order: '.$needle."\n".$haystack);
            $offset = $position + strlen($needle);
        }
    }

    public function testBlockIsValidBashAndNamesOnlyTheAccountsOwnProcesses(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-docker-help-syntax-');
        $this->pmssWriteFile($dir.'/block.sh', $this->recipe());
        $result = $this->pmssExecShellCommand('bash -n '.escapeshellarg($dir.'/block.sh'));
        $this->assertSame(0, $result['rc'], $result['output']);
        foreach (explode("\n", $this->recipe()) as $line) {
            if (preg_match('/\b(pkill|pgrep)\b/', $line) !== 1) continue;
            $this->assertMatches('/-u "\$\(id -u\)"|-P "\$shims"/', $line, 'unscoped signal or lookup: '.$line);
        }
    }

    public function testDaemonThatStopsWhenAskedIsNotKilledAndLeavesNoContainersToClean(): void
    {
        $log = $this->runRecipe('exits');
        $this->assertInOrder(['pkill -x -u 1000 rootlesskit', 'sleep 30'], $log);
        $this->assertStringNotContainsString('kill -KILL', $log);
        $this->assertStringNotContainsString('-P', $log);
    }

    public function testWedgedDaemonIsKilledFirstThenItsContainersAreStoppedGentlyThenForcefully(): void
    {
        $log = $this->runRecipe('wedged');
        $this->assertInOrder(['pkill -x -u 1000 rootlesskit', 'sleep 30', 'kill -KILL 111', 'kill -KILL 222', 'sleep 2',
            'pkill -TERM -P 333,444', 'sleep 15', 'pkill -KILL -P 333,444', 'kill -KILL 333 444'], $log);
    }

    public function testPidReusedByAnotherProgramIsNotKilled(): void
    {
        $log = $this->runRecipe('reused');
        $this->assertStringNotContainsString('kill -KILL 111', $log);
        $this->assertStringContainsString('kill -KILL 222', $log);
    }

    public function testNewDaemonStartedByTheWatchdogKeepsItsContainers(): void
    {
        $log = $this->runRecipe('newdaemon');
        $this->assertStringNotContainsString('-P', $log);
        $this->assertStringNotContainsString('555', $log);
    }
}
