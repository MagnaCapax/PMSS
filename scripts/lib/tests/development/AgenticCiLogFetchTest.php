<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/CodexLauncherTestCase.php';

/** The CI repair launcher and its fetcher against a gh stand-in that answers only the calls they make: no network, no auth. */
class AgenticCiLogFetchTest extends CodexLauncherTestCase
{
    private const LOG_BUILD = "T ##[group]Run scripts/testing/test-php.sh\nT [FAIL] FooTest::testBar - wrong\nT ##[error]Process completed with exit code 1.\n";
    private const LOG_LINT = "T ##[group]Run php73-lint\nT PHP Parse error: syntax error in etc/a.php\nT ##[error]Process completed with exit code 255.\n";

    /** Jobs 71, 72, 73 of a run, each with the conclusion named for it. */
    private function jobs(array $conclusions): array
    {
        $jobs = [];
        foreach (array_keys($conclusions) as $i => $name) {
            $jobs[] = ['id' => 71 + $i, 'name' => $name, 'status' => 'completed', 'conclusion' => $conclusions[$name]];
        }
        return $jobs;
    }

    private function branch(): string
    {
        return trim((string) shell_exec('git -C '.escapeshellarg($this->launcherRoot).' rev-parse --abbrev-ref HEAD'));
    }

    /** Run 7 failed (build and php73-lint failed, smoke passed) five hours ago; $over replaces whole parts of this. */
    private function ghFixture(array $over = []): string
    {
        $branch = $this->branch();
        $row = static function (int $id, string $status, string $conclusion, string $b, string $event = 'push'): array {
            return ['databaseId' => $id, 'headBranch' => $b, 'event' => $event, 'status' => $status, 'conclusion' => $conclusion];
        };
        $detail = static function (int $id, string $status, string $conclusion) use ($branch): array {
            return ['id' => $id, 'name' => 'CI', 'status' => $status, 'conclusion' => $conclusion, 'event' => 'push', 'head_branch' => $branch,
                'head_sha' => 'abc1234', 'html_url' => 'https://github.test/runs/'.$id, 'created_at' => gmdate('c', time() - 5 * 3600)];
        };
        $fixture = array_replace([
            'runs' => [$row(10, 'in_progress', '', $branch), $row(9, 'completed', 'success', 'other'),
                $row(8, 'completed', 'success', $branch, 'workflow_dispatch'), $row(7, 'completed', 'failure', $branch), $row(6, 'completed', 'success', $branch)],
            'run' => ['7' => $detail(7, 'completed', 'failure'), '9' => $detail(9, 'completed', 'success'), '10' => $detail(10, 'in_progress', '')],
            'jobs' => ['7' => $this->jobs(['build' => 'failure', 'smoke' => 'success', 'php73-lint' => 'failure'])],
            'logs' => ['71' => self::LOG_BUILD, '73' => self::LOG_LINT],
        ], $over);
        $path = $this->tempDir.'/gh-fixture.json';
        file_put_contents($path, json_encode($fixture));
        // gh 2.46 behaviour for an old run: `run view` prints no jobs and no log; only the REST endpoints answer in full.
        file_put_contents($this->tempDir.'/bin/gh', <<<'PHP'
#!/usr/bin/env php
<?php
$a = array_slice($argv, 1);
$file = getenv('PMSS_TEST_GH_FIXTURE');
file_put_contents($file.'.calls', implode(' ', $a)."\n", FILE_APPEND);
$f = json_decode(file_get_contents($file), true);
$last = (string) end($a);
if (array_slice($a, 0, 2) === ['run', 'list']) { echo json_encode($f['runs']); exit(0); }
if (array_slice($a, 0, 2) === ['run', 'view']) { echo in_array('status', $a, true) ? "completed\n" : ''; exit(0); }
if (($a[0] ?? '') === 'api') {
    if (preg_match('#actions/runs/(\d+)/jobs(\?|$)#', $last, $m)) { $j = $f['jobs'][$m[1]] ?? []; echo json_encode(['total_count' => count($j), 'jobs' => $j]); exit(0); }
    if (preg_match('#actions/runs/(\d+)$#', $last, $m) && isset($f['run'][$m[1]])) { echo json_encode($f['run'][$m[1]]); exit(0); }
    if (preg_match('#actions/jobs/(\d+)/logs$#', $last, $m) && isset($f['logs'][$m[1]])) { echo $f['logs'][$m[1]]; exit(0); }
    fwrite(STDERR, "gh: HTTP 404\n"); exit(1);
}
exit(0);
PHP
        );
        chmod($this->tempDir.'/bin/gh', 0755);
        $this->launcherEnv['PMSS_TEST_GH_FIXTURE'] = $path;
        return $path;
    }

    /** The fetcher alone, in the launcher checkout; [exit code, output, output directory]. */
    private function fetch(array $args): array
    {
        $out = $this->tempDir.'/out';
        @mkdir($out);
        // The environment prefix sits after the cd, so that it reaches php and not only the cd.
        $cmd = 'cd '.escapeshellarg($this->launcherRoot).' && '.$this->pmssBuildCommandEnvironmentPrefix($this->launcherEnv)
            .$this->pmssBuildArgvCommand(array_merge(['php', $this->launcherRoot.'/development/lib/ci-run-fetch.php', '--out='.$out], $args));
        $result = $this->pmssExecShellCommand($cmd);
        return [$result['rc'], $result['output'], $out];
    }

    private function workspaceFile(string $name): string
    {
        $found = glob($this->tempDir.'/artifacts/pmss-ci-codex-*/'.$name);
        $this->assertSame(1, count($found), 'one workspace file '.$name);
        return (string) file_get_contents($found[0]);
    }

    public function testEveryFailedJobGetsItsLogAndOnlyThose(): void
    {
        $this->ghFixture();
        [$rc, $text, $out] = $this->fetch(['--run-id=7']);
        $this->assertSame(0, $rc, $text);
        $this->assertSame(self::LOG_BUILD, file_get_contents($out.'/job-build.log'));
        $this->assertSame(self::LOG_LINT, file_get_contents($out.'/job-php73-lint.log'));
        $this->assertFalse(file_exists($out.'/job-smoke.log'));
        $this->assertStringContainsAllStrings(['CI run 7', 'build: failure, whole log '.$out.'/job-build.log', 'smoke: success',
            'php73-lint: failure, whole log '.$out.'/job-php73-lint.log'], (string) file_get_contents($out.'/ci-summary.txt'));
    }

    public function testAPhp73LintOnlyFailureGetsItsLogFetched(): void
    {
        $this->ghFixture(['jobs' => ['7' => $this->jobs(['build' => 'success', 'smoke' => 'success', 'php73-lint' => 'failure'])]]);
        [$rc, $text, $out] = $this->fetch(['--run-id=7']);
        $this->assertSame(0, $rc, $text);
        $this->assertSame(self::LOG_LINT, file_get_contents($out.'/job-php73-lint.log'));
        $this->assertFalse(file_exists($out.'/job-build.log'));
    }

    public function testARunFiveHoursOldIsFetchedThroughGhApiNeverRunView(): void
    {
        $calls = $this->ghFixture().'.calls';
        [$rc, $text, $out] = $this->fetch(['--run-id=7']);
        $this->assertSame(0, $rc, $text);
        $this->assertSame(self::LOG_BUILD, file_get_contents($out.'/job-build.log'));
        $this->assertStringContainsAndOmitsStrings(['api repos/{owner}/{repo}/actions/jobs/71/logs'], ['run view'], (string) file_get_contents($calls));
    }

    public function testAnEmptyJobLogFailsLoudlyNamingTheJob(): void
    {
        $this->ghFixture(['logs' => ['71' => '', '73' => self::LOG_LINT]]);
        [$rc, $text] = $this->fetch(['--run-id=7']);
        $this->assertSame(1, $rc);
        $this->assertStringContainsAllStrings(["job 'build' (id 71) failed but its log came back empty"], $text);
    }

    public function testRunIdIsHonouredWithoutListingRuns(): void
    {
        $calls = $this->ghFixture().'.calls';
        [$rc, , $out] = $this->fetch(['--run-id=7']);
        $this->assertSame(0, $rc);
        $this->assertFalse(file_exists($out.'/runs.json'));
        $this->assertStringNotContainsString('run list', (string) file_get_contents($calls));
    }

    public function testWithoutRunIdTheNewestCompletedPushRunOfTheBranchIsRepaired(): void
    {
        $this->ghFixture();   // 10 in flight, 9 on another branch, 8 a manual dispatch: run 7 is the one
        [$rc, $text] = $this->fetch([]);
        $this->assertSame(0, $rc, $text);
        $this->assertStringContainsString('[codex-ci] run 7: failure', $text);
    }

    public function testAGreenRunExitsThreeAndARunInFlightIsRefused(): void
    {
        $this->ghFixture();
        [$rc, , $out] = $this->fetch(['--run-id=9']);
        $this->assertSame(3, $rc);
        $this->assertFalse(file_exists($out.'/ci-summary.txt'));
        [$rc, $text] = $this->fetch(['--run-id=10']);
        $this->assertSame(1, $rc);
        $this->assertStringContainsString('run 10 is in_progress, not completed', $text);
    }

    public function testJobOptionNarrowsToTheNamedFailedJob(): void
    {
        $this->ghFixture();
        [$rc, $text, $out] = $this->fetch(['--run-id=7', '--job=php73-lint']);
        $this->assertSame(0, $rc, $text);
        $this->assertFalse(file_exists($out.'/job-build.log'));
        [$rc, $text] = $this->fetch(['--run-id=7', '--job=smoke']);
        $this->assertSame(1, $rc);
        $this->assertStringContainsString("no job named 'smoke' has the conclusion failure", $text);
    }

    public function testAFailedRunWithNoFailedJobNamesEveryJobsConclusion(): void
    {
        $this->ghFixture(['jobs' => ['7' => $this->jobs(['build' => 'success', 'smoke' => 'cancelled'])]]);
        [$rc, $text] = $this->fetch(['--run-id=7']);
        $this->assertSame(1, $rc);
        $this->assertStringContainsString('(jobs: build=success, smoke=cancelled)', $text);
    }

    public function testAssistantGetsTheSummaryAndTheExcerptNeverTheWholeLogs(): void
    {
        $this->ghFixture();
        $result = $this->launch('agentic-ci.sh', ['--autocommit', '--exec', 'codex exec']);
        $this->assertSame(0, $result['rc'], $result['output']);
        $this->assertStringContainsAndOmitsStrings(['ci-summary.txt', 'failed-steps.log'], ['job-build.log', 'job-php73-lint.log'],
            $this->workspaceFile('prompt.txt'));
        $this->assertStringContainsAllStrings(['[FAIL] FooTest::testBar', 'PHP Parse error: syntax error'], $this->workspaceFile('failed-steps.log'));
        $this->assertTrue(file_exists($this->tempDir.'/assistant.json'));
    }

    public function testRunIdMustBeANumberAndCostsNoGithubCall(): void
    {
        $calls = $this->ghFixture().'.calls';
        foreach (['--run-id=abc', '--run-id=', '--run-id=7x'] as $arg) {
            $this->assertSame(2, $this->launch('agentic-ci.sh', [$arg])['rc'], $arg);
        }
        $this->assertFalse(file_exists($calls));
    }

    public function testAGreenRunEndsTheLauncherWithoutStartingTheAssistant(): void
    {
        $this->ghFixture();
        foreach ([['--run-id=9'], ['--run-id', '9']] as $args) {   // both spellings reach the fetcher: run 9 is not the newest completed run
            $result = $this->launch('agentic-ci.sh', $args);
            $this->assertSame(0, $result['rc'], $result['output']);
            $this->assertStringContainsString('CI is green. Nothing to fix.', $result['output']);
        }
        $this->assertFalse(file_exists($this->tempDir.'/assistant.json'));
    }

    public function testFailedLogsWithoutAFailedStepStopTheLauncherLoudly(): void
    {
        $this->ghFixture(['logs' => ['71' => "T build output only\n", '73' => "T lint output only\n"]]);
        $result = $this->launch('agentic-ci.sh', []);
        $this->assertSame(1, $result['rc']);
        $this->assertStringContainsString('no failed step found in the failed job logs', $result['output']);
        $this->assertFalse(file_exists($this->tempDir.'/assistant.json'));
    }

    public function testPromptEndsInTheFourFormContractAndKeepsItsRails(): void
    {
        $text = $this->pmssReadRepoFile('development/prompts/ci.txt');
        $this->assertStringContainsAllStrings(['CI-RESULT: fixed', 'CI-RESULT: needs-ruling: <test> -- <ruling needed>',
            'CI-RESULT: evidence-missing: <what>', 'CI-RESULT: other: <why>', 'NEVER fix a failing CI test by relaxing its assertion',
            'do not touch frozen paths'], $text);
    }
}
