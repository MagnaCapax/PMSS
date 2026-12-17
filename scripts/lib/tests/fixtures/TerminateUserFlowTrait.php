<?php
namespace PMSS\Tests;

/** Run the unchanged account termination script with its host-facing primitives recorded, never executed. */
trait TerminateUserFlowTrait
{
    /**
     * @param list<string> $args  command line after the script name
     * @param string $scenario    host state, see fixtures/terminateUserFlow.php
     * @return array{rc:int,out:string,events:array,steps:array,names:array}
     */
    protected function pmssRunTerminateFlow(array $args, string $scenario = 'normal'): array
    {
        $source = $this->pmssReadRepoFile('scripts/terminateUser.php');
        $source = str_replace('__DIR__', var_export($this->pmssRepoPath('scripts'), true), substr($source, strpos($source, '<?php') + 5));
        $logs = $this->pmssMakeTempDir('pmss-terminate-flow-');
        $script = '\define("PMSS_USER_LOG_JSON", '.var_export($logs.'/users.jsonl', true).');'
            .'\define("PMSS_USER_LOG_TEXT", '.var_export($logs.'/users.log', true).');'
            .'$argv = '.var_export(array_merge(['terminateUser.php'], $args), true).';'
            .'$GLOBALS["scenario"] = '.var_export($scenario, true).';'
            .'require '.var_export($this->pmssRepoPath('scripts/lib/tests/fixtures/terminateUserFlow.php'), true).';'
            .'eval('.var_export('namespace TerminateFlowFixture;'.$source, true).');';
        $result = $this->pmssExecShellCommand('timeout --kill-after=5 60 '.$this->pmssBuildInlinePhpCommand($script).' </dev/null');
        $parts = explode('@@EVENTS@@', $result['output']);
        $events = json_decode((string) end($parts), true);
        $this->assertTrue(is_array($events), 'termination run produced no event record: '.$result['output']);
        $steps = array_values(array_filter($events, static function (array $event): bool { return $event[0] === 'step'; }));
        return ['rc' => $result['rc'], 'out' => $parts[0], 'events' => $events, 'steps' => $steps,
            'names' => array_map(static function (array $step): string { return $step[1]; }, $steps)];
    }

    /** Position in the whole run of a recorded step (by name) or of a recorded event (by kind). */
    protected function pmssTerminateFlowPosition(array $flow, string $name): int
    {
        foreach ($flow['events'] as $index => $event) {
            if ($event[0] === $name || (isset($event[1]) && $event[1] === $name)) return $index;
        }
        $this->assertTrue(false, 'termination run never recorded '.$name);
        return -1;
    }
}
