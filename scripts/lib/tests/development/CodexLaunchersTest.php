<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/CodexLauncherTestCase.php';

class CodexLaunchersTest extends CodexLauncherTestCase
{
    public function testAllLauncherPathsUsePinnedDefaultsAndSeparateShards(): void
    {
        $entries = ['agentic.sh', 'agentic-refactor.sh', 'agentic-ci.sh', 'agentic-issues.sh',
            'agentic-qa.sh', 'codex.sh', 'codex-headless.sh', 'codex-refactor.sh', 'codex-ci.sh', 'ci.sh',
            'ci-logs.sh', 'codex-run.sh'];
        $models = [];
        foreach ($entries as $entry) {
            $args = $entry === 'codex-run.sh' ? ['run', '--prompt', 'fixture'] : [];
            if ($entry === 'ci-logs.sh') {
                $args[] = 'codex';
            }
            $args[] = '--dry-run';
            $result = $this->launch($entry, $args);
            $this->assertSame(0, $result['rc'], $entry.': '.$result['output']);
            $this->assertStringContainsString('model_reasoning_effort="high"', $result['output'], $entry);
            $this->assertSame(1, preg_match('/\bmodel="([^"]+)"/', $result['output'], $model), $entry.' pins no model');
            $models[$model[1]] = true;
        }
        $this->assertSame(1, count($models), 'every launcher pins the same default model: '.implode(', ', array_keys($models)));
        $this->assertFalse(file_exists($this->tempDir.'/assistant.json'), 'a dry run never starts the assistant');
    }

    public function testPromptTransportPreservesQuotesNewlinesAndSpacePaths(): void
    {
        $prompt = "Fixture 'quote' \"double\" ".'$() `literal` & ##PROMPT_STDIN## ##PROMPT_FILE## ##PROMPT##'."\nSecond line";
        foreach (['', ' ##PROMPT_STDIN##', ' ##PROMPT##', ' ##PROMPT_FILE##'] as $placeholder) {
            $result = $this->launch('codex-run.sh', ['run', '--prompt', $prompt,
                '--outdir', $this->tempDir.'/output with spaces', '--exec', 'codex exec'.$placeholder]);
            $this->assertSame(0, $result['rc'], $result['output']);
            $capture = $this->pmssReadJsonArrayFile($this->tempDir.'/assistant.json');
            $this->assertSame($this->launcherRoot, $capture['cwd']);
            $this->assertStringContainsString('model="gpt-6.1-sol"', implode(' ', $capture['args']));
            $payload = $placeholder === ' ##PROMPT_STDIN##' ? $capture['stdin'] : implode(' ', $capture['args']);
            if ($placeholder === ' ##PROMPT_FILE##') {
                $payload = file_get_contents($this->tempDir.'/output with spaces/prompt.txt');
                $this->assertTrue(in_array($this->tempDir.'/output with spaces/prompt.txt', $capture['args'], true));
            }
            $this->assertStringContainsString($prompt, $payload);
        }
    }

    public function testNonTerminalPromptInvocationDoesNotWaitForStdinEof(): void
    {
        $promptFile = $this->tempDir.'/prompt.txt';
        file_put_contents($promptFile, 'Never wait for caller stdin');
        foreach (['codex exec', 'codex exec ##PROMPT##', 'codex exec ##PROMPT_FILE##',
            'codex exec ##PROMPT_STDIN##'] as $command) {
            // Keep the parent's pipe open until the child exits. The timeout only ends a hang; a healthy launcher exits at once.
            $args = ['timeout', '--kill-after=1s', '30s', 'bash', '-c',
                'source "$1"; codex_invoke "$2" "$3"', '_',
                $this->launcherRoot.'/development/lib/codex-exec.sh', $command, $promptFile];
            $process = proc_open($this->pmssBuildArgvCommand($args),
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes,
                $this->launcherRoot, $this->launcherEnv);
            $this->assertTrue(is_resource($process));
            $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            fclose($pipes[0]);
            $rc = proc_close($process);
            $this->assertSame(0, $rc, $command.': '.$output);
            $capture = $this->pmssReadJsonArrayFile($this->tempDir.'/assistant.json');
            $this->assertSame($command === 'codex exec ##PROMPT_STDIN##' ? 'Never wait for caller stdin' : '',
                $capture['stdin'], $command);
        }
    }

    public function testInteractivePromptInvocationKeepsTerminalStdin(): void
    {
        $promptFile = $this->tempDir.'/prompt.txt';
        file_put_contents($promptFile, 'interactive');
        $this->assertSame(0, $this->pmssExecShellCommand('command -v script')['rc'], 'this test needs the util-linux `script` program to give the child a terminal');
        foreach (['bash -c "test -t 0" ##PROMPT##', 'bash -c "test -t 0"'] as $command) {
            $inner = $this->pmssBuildArgvCommand(['bash', '-c', 'source "$1"; codex_invoke "$2" "$3"', '_',
                $this->launcherRoot.'/development/lib/codex-exec.sh', $command, $promptFile]);
            $result = $this->pmssExecShellCommand('timeout --kill-after=1s 30s script -q -e -c '
                .escapeshellarg($inner).' /dev/null < /dev/null', $this->launcherEnv);
            $this->assertSame(0, $result['rc'], $command.': '.$result['output']);
        }
    }

    public function testExplicitModelsAndReasoningFollowDefaults(): void
    {
        $result = $this->launch('codex-run.sh', ['run', '--prompt', 'fixture', '--exec',
            'codex exec --model chosen-model -c \'model_reasoning_effort="low"\'']);
        $this->assertSame(0, $result['rc'], $result['output']);
        $args = $this->pmssReadJsonArrayFile($this->tempDir.'/assistant.json')['args'];
        $this->assertOrderedStrings(['model="gpt-6.1-sol"', 'chosen-model', 'model_reasoning_effort="low"'], implode(' ', $args));
    }

    public function testCustomAutocommitPromptUsesDefaultOrExplicitPrefix(): void
    {
        foreach (['Inspect only the fixture.' => 'refactor(compression):',
            'COMMIT PREFIX OVERRIDE: Use "refactor(decompose):" as commit prefix.' => 'refactor(decompose):'] as $prompt => $prefix) {
            $result = $this->launch('codex-refactor.sh', ['--dry-run', '--autocommit', '--prompt', $prompt]);
            $this->assertSame(0, $result['rc'], $result['output']);
            $files = glob($this->tempDir.'/artifacts/pmss-refactor-codex-*/prompt.txt');
            $matches = array_filter($files, static function ($file) use ($prompt, $prefix) {
                $text = file_get_contents($file);
                return strpos($text, $prompt) === 0 && strpos($text, 'PREFIX = '.$prefix) !== false;
            });
            $this->assertTrue(count($matches) > 0);
        }
    }

    public function testSandboxOverridesKeepTheirExactArguments(): void
    {
        foreach (['-s read-only', '--sandbox read-only', '--sandbox=read-only',
            '-c \'sandbox_mode="read-only"\'', '--dangerously-bypass-approvals-and-sandbox'] as $override) {
            $result = $this->launch('codex-run.sh', ['run', '--prompt', 'fixture', '--exec', 'codex exec '.$override]);
            $this->assertSame(0, $result['rc'], $result['output']);
            $args = $this->pmssReadJsonArrayFile($this->tempDir.'/assistant.json')['args'];
            $this->assertFalse(in_array('--sandbox', array_slice($args, 0, array_search('exec', $args, true)), true));
            $this->assertFalse(in_array('danger-full-access', $args, true));
            $this->assertTrue(in_array('sandbox_mode="danger-full-access"', $args, true));
            $this->assertTrue(in_array('read-only', $args, true) || in_array('--sandbox=read-only', $args, true)
                || in_array('sandbox_mode="read-only"', $args, true) || in_array('--dangerously-bypass-approvals-and-sandbox', $args, true));
        }
    }

    public function testRemovedNoSandboxSwitchCannotLeaveCodexReadOnly(): void
    {
        // PMSS_CODEX_NO_SANDBOX=1 used to drop the sandbox_mode config, and Codex then defaulted to read-only.
        $result = $this->launch('codex-run.sh', ['run', '--prompt', 'fixture', '--exec', 'codex exec'], ['PMSS_CODEX_NO_SANDBOX' => '1']);
        $this->assertSame(0, $result['rc'], $result['output']);
        $args = $this->pmssReadJsonArrayFile($this->tempDir.'/assistant.json')['args'];
        $this->assertTrue(in_array('sandbox_mode="danger-full-access"', $args, true), 'sandbox_mode must still be injected');
        $this->assertStringNotContainsString('sandbox disabled', $result['output']);
    }

    public function testPromptReadsOnlyTheAgentsRailsUpFrontAndDocsOnDemand(): void
    {
        // A mandatory read of every doc and ADR used up the context budget before the first edit.
        $outdir = $this->tempDir.'/prompt-context';
        $result = $this->launch('codex-run.sh', ['run', '--prompt', 'fixture', '--outdir', $outdir, '--exec', 'codex exec']);
        $this->assertSame(0, $result['rc'], $result['output']);
        $prompt = (string) file_get_contents($outdir.'/prompt.txt');
        $this->assertSame(1, substr_count($prompt, 'Context to open'));
        $this->assertStringContainsString('Open on demand', $prompt);
        list($upFront, $onDemand) = explode('Open on demand', $prompt, 2);
        $this->assertStringContainsAllStrings(['AGENTS.md', 'AGENTS.local.md'], $upFront);
        $this->assertStringNotContainsString('docs/contracts.md', $upFront);
        $this->assertStringNotContainsString('docs/adr/', $upFront);
        $this->assertStringContainsAllStrings(['docs/architecture.md', 'docs/contracts.md', 'docs/adr/'], $onDemand);
        $issues = $this->pmssReadRepoFile('development/prompts/issues.txt');
        $this->assertStringNotContainsString('Context to open', $issues);
        $this->assertStringNotContainsString('docs/contracts.md', $issues);
    }

    public function testRefactorLaunchesWithoutExtraArgsAndNormalizesYolo(): void
    {
        foreach ([[], ['--yolo'], ['--ask-for-approval', 'never']] as $extra) {
            $result = $this->launch('codex-refactor.sh', array_merge(['--prompt', 'Inspect the fixture.'], $extra));
            $this->assertSame(0, $result['rc'], $result['output']);
            $args = $this->pmssReadJsonArrayFile($this->tempDir.'/assistant.json')['args'];
            $this->assertFalse(in_array('--ask-for-approval', $args, true));
            if ($extra) {
                $this->assertTrue(in_array('approval_policy="never"', $args, true));
            }
            $this->assertSame([], glob($this->tempDir.'/claims/*'));
            $this->assertStringContainsString('[agentic-refactor] done', $result['output']);
        }
    }

    public function testMissingOptionValuesFailWithoutLoopingOrLaunching(): void
    {
        foreach (['--prompt', '--exec', '--outdir', '--event-log', '--context'] as $option) {
            $result = $this->launch('codex-run.sh', ['run', $option]);
            $this->assertSame(2, $result['rc'], $result['output']);
        }
        $this->assertFalse(file_exists($this->tempDir.'/assistant.json'));
    }

    public function testExplicitApprovalConfigBeatsConvenienceYolo(): void
    {
        foreach ([['-c', 'approval_policy="on-request"'], ['--config=approval_policy="on-request"']] as $config) {
            $result = $this->launch('codex-headless.sh', array_merge(['--prompt', 'fixture', '--yolo', '--'], $config));
            $this->assertSame(0, $result['rc'], $result['output']);
            $args = $this->pmssReadJsonArrayFile($this->tempDir.'/assistant.json')['args'];
            $this->assertFalse(in_array('approval_policy="never"', $args, true));
            $this->assertStringContainsString('approval_policy="on-request"', implode(' ', $args));
        }
    }
}
