<?php
namespace PMSS\Tests;

require_once __DIR__.'/MiniMachine.php';

/**
 * What a test needs to run PHP code of the product as root in a mini machine: the machine itself (skipping where a host cannot make
 * one) and a way to run a piece of PHP in it, as root or as one of its accounts. Used inside a TestCase.
 */
trait MiniMachineCaseTrait
{
    /**
     * A machine with the repository installed (scripts/ at /scripts, etc/ at /etc). The test skips where the host cannot make machines,
     * or, with $owners, cannot give files other owners.
     */
    private function miniMachine(bool $owners = true): MiniMachine
    {
        $this->miniMachineRequire($owners);
        return new MiniMachine($this->pmssMakeTempDir('pmss-mini-'), dirname(__DIR__, 4));
    }

    /** Check capabilities without choosing the repository or allocating a custom machine directory. */
    private function miniMachineRequire(bool $owners = false): void
    {
        $reason = $owners ? MiniMachine::ownersUnavailable() : MiniMachine::unavailable();
        if ($reason !== '') {
            throw new SkipTest($reason);
        }
    }

    /** Select changes mentioning a path or account, retaining their order. @param string[] $changes */
    private function touching(array $changes, string $needle): array
    {
        return array_values(array_filter($changes, static function (string $change) use ($needle): bool {
            return strpos($change, $needle) !== false;
        }));
    }

    /**
     * Run PHP code in the machine, as root or as the named account (with runuser, as the product's own commands do), and return the
     * run as MiniMachine::run() does. The code starts after "<?php"; echo what the test wants to read back.
     *
     * @param array<string, string> $env
     * @return array{rc:int, output:string, calls:array<int, string[]>, changes:string[]}
     */
    private function phpIn(MiniMachine $machine, string $code, ?string $account = null, array $env = []): array
    {
        $argv = ['php', '-r', $code];
        return $machine->run($account === null ? $argv : array_merge(['runuser', '-u', $account, '--'], $argv), $env);
    }

    /**
     * Run a command in the machine as the named account (with runuser, as the product's own commands do), with HOME set to the account's
     * home, and return the run as MiniMachine::run() does.
     *
     * @param string[] $argv
     * @return array{rc:int, output:string, calls:array<int, string[]>, changes:string[]}
     */
    private function asAccount(MiniMachine $machine, string $account, array $argv, int $timeout = 120): array
    {
        return $machine->run(array_merge(['runuser', '-u', $account, '--', 'env', 'HOME=/home/'.$account], $argv), [], $timeout);
    }

    /**
     * The value the code printed as a line "RESULT <json>" (the last such line); the test fails with the command's output when there
     * is none, which means the command stopped before its end.
     *
     * @param array{rc:int, output:string} $run
     * @return array<int|string, mixed>
     */
    private function resultOf(array $run): array
    {
        foreach (array_reverse(explode("\n", $run['output'])) as $line) {
            $value = strpos($line, 'RESULT ') === 0 ? json_decode(substr($line, 7), true) : null;
            if (is_array($value)) {
                return $value;
            }
        }
        $this->fail('the command did not reach its end (exit code '.$run['rc'].'): '.$run['output']);
        return [];
    }
}
