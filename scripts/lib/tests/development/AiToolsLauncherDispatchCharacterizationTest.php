<?php
/** Lock AI launcher provider dispatch, passthrough and execution-failure fallback without starting tools. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../update/apps/aiToolsCodex.php';

class AiToolsLauncherDispatchCharacterizationTest extends TestCase
{
    /** Keep the actual assembled controller; replace only account/runtime observations and child execution. */
    private function dispatch(string $tool, string $mode): array
    {
        $content = \pmssAiToolsLauncherRead($this->pmssRepoPath('scripts/lib/update/apps/templates/pmss-ai-launch.php'));
        foreach (['CodexEnvironment', 'NodeRuntimePath', 'CodexExec', 'CodexState', 'ClaudeState', 'GeminiState'] as $name) {
            $content = str_replace('function pmssAi'.$name.'(', 'function pmssFixtureUnused'.$name.'(', $content, $count);
            $this->assertSame(1, $count, $name);
        }
        $path = $this->pmssMakeTempDir('pmss-ai-dispatch-').'/launcher.php';
        file_put_contents($path, $content);
        $script = <<<'PHP'
function pmssAiCodexEnvironment(): array { return $GLOBALS['fixtureEnv']; }
function pmssAiNodeRuntimePath(array $env): array { $GLOBALS['trace'][] = 'node'; return $env; }
function fixtureState(string $provider): array {
    $GLOBALS['trace'][] = $provider;
    if ($GLOBALS['mode'] === 'state-failure') throw new RuntimeException('fixture state failure');
    return ['uid' => 1000, 'keyFileValid' => true, 'key' => 'fixture-service-key',
        'endpoint' => 'https://credits.example/v1', 'configChoice' => false];
}
function pmssAiCodexState(array $env): array { return fixtureState('codex'); }
function pmssAiClaudeState(array $env): array { return fixtureState('claude'); }
function pmssAiGeminiState(array $env): array { return fixtureState('gemini'); }
function pmssAiCodexExec(array $decision) {
    $GLOBALS['decisions'][] = $decision;
    if ($GLOBALS['mode'] === 'exec-failure' && count($GLOBALS['decisions']) === 1) throw new RuntimeException('fixture exec failure');
    echo json_encode(['trace' => $GLOBALS['trace'], 'decisions' => $GLOBALS['decisions']]);
    exit(17);
}
PHP;
        $env = ['HOME' => '/fixture/home'];
        if ($mode === 'own-key') $env[['codex' => 'OPENAI_API_KEY', 'claude' => 'ANTHROPIC_API_KEY', 'gemini' => 'GEMINI_API_KEY'][$tool]] = 'own';
        $script .= '$fixtureEnv = '.var_export($env, true).'; $mode = '.var_export($mode, true).'; $trace = $decisions = [];'
            .'$argv = ["launcher.php", '.var_export($tool, true).', "fixture argument"];'
            .'$_SERVER["SCRIPT_FILENAME"] = '.var_export($path, true).'; require '.var_export($path, true).';';
        $run = $this->pmssExecInlinePhpWithTempStderr($script);
        return $run['result'] + ['stderr' => (string) file_get_contents($run['stderrPath'])];
    }

    public function testProviderSelectionAndOriginalEnvironmentFallback(): void
    {
        foreach (['codex', 'claude', 'gemini'] as $tool) {
            foreach (['credits', 'own-key', 'state-failure', 'exec-failure'] as $mode) {
                $result = $this->dispatch($tool, $mode);
                $this->assertSame(17, $result['rc']);
                $this->assertSame('', $result['stderr']);
                $payload = json_decode($result['output'], true);
                $this->assertTrue(is_array($payload));
                $this->assertSame($tool === 'codex' ? [$tool] : ['node', $tool], $payload['trace']);
                $decisions = $payload['decisions'];
                $this->assertSame($mode === 'exec-failure' ? 2 : 1, count($decisions));
                $this->assertSame(in_array($mode, ['credits', 'exec-failure'], true), $decisions[0]['notice']);
                if ($mode !== 'credits') {
                    $last = end($decisions);
                    $env = ['HOME' => '/fixture/home'];
                    if ($mode === 'own-key') $env[['codex' => 'OPENAI_API_KEY', 'claude' => 'ANTHROPIC_API_KEY', 'gemini' => 'GEMINI_API_KEY'][$tool]] = 'own';
                    $binary = ['codex' => '/opt/pmss/ai-tools/codex/codex-rust-v0.93.0',
                        'claude' => '/opt/pmss/ai-tools/npm/claude/bin/claude', 'gemini' => '/opt/pmss/ai-tools/npm/gemini/bin/gemini'][$tool];
                    $this->assertSame(['argv' => [$binary, 'fixture argument'], 'env' => $env, 'notice' => false], $last);
                }
            }
        }
    }

    public function testUnknownToolKeepsExit127WithoutExecution(): void
    {
        foreach (['', 'unknown', 'CODEX', '--help', 'claude-extra'] as $tool) {
            $result = $this->dispatch($tool, 'credits');
            $this->assertSame(127, $result['rc']);
            $this->assertSame('', $result['output']);
            $this->assertSame('', $result['stderr']);
        }
    }
}
