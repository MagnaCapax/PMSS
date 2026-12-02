<?php
/** Lock AI launcher JSON choices, config option consumption and environment default order. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../update/apps/templates/pmss-ai-launch.php';

class AiToolsLauncherPolicyCharacterizationTest extends TestCase
{
    public function testJsonChoiceFallbacksRetainProviderPolicy(): void
    {
        $path = $this->pmssMakeTempDir('pmss-ai-json-').'/settings.json';
        $this->assertSame([], \pmssAiJsonSettingsRead($path));
        foreach (['state', 'settings', 'credentials'] as $kind) $this->assertFalse(\pmssAiClaudeFileChoice($path, $kind));
        $this->assertFalse(\pmssAiGeminiSettingsChoice($path));
        foreach (['{', '', 'null', 'true', '12', '"text"', '{}', '[]', '{"env":null}', '{"env":"ANTHROPIC_MODEL"}',
            '{"oauthAccount":null}', '{"primaryApiKey":null}', '{"apiKeyHelper":null}',
            '{"env":{"ANTHROPIC_MODEL":null}}', '{"security":{"auth":{"selectedType":null}}}'] as $json) {
            file_put_contents($path, $json);
            $data = json_decode($json, true);
            $invalid = !is_array($data);
            $this->assertSame($invalid ? null : $data, \pmssAiJsonSettingsRead($path));
            $this->assertSame($invalid || isset($data['oauthAccount']) || array_key_exists('oauthAccount', $data ?? [])
                || array_key_exists('primaryApiKey', $data ?? []), \pmssAiClaudeFileChoice($path, 'state'), $json);
            $this->assertSame($invalid || $json === '{"apiKeyHelper":null}' || $json === '{"env":{"ANTHROPIC_MODEL":null}}',
                \pmssAiClaudeFileChoice($path, 'settings'), $json);
            $this->assertSame($invalid || $json === '{"security":{"auth":{"selectedType":null}}}',
                \pmssAiGeminiSettingsChoice($path), $json);
            $this->assertTrue(\pmssAiClaudeFileChoice($path, 'credentials'));
        }
        unlink($path);
        symlink($path.'.missing', $path);
        $this->assertSame(null, \pmssAiJsonSettingsRead($path));
        $this->assertTrue(\pmssAiClaudeFileChoice($path, 'state'));
        $this->assertTrue(\pmssAiClaudeFileChoice($path, 'credentials'));
        $this->assertTrue(\pmssAiGeminiSettingsChoice($path));
    }

    public function testConfigSpellingsConsumeOnlyTheirOwnValues(): void
    {
        foreach (['-c', '--config', '--config=', '-cVALUE'] as $form) {
            foreach (['model="own"' => true, 'model_provider="own"' => true, 'model_providers.own={}' => true,
                'profile="own"' => false, 'unrelated=1' => false, '' => false] as $value => $choice) {
                $args = $form === '-c' || $form === '--config' ? [$form, $value]
                    : [($form === '-cVALUE' ? '-c' : $form).$value];
                $this->assertSame($choice, \pmssAiCodexHasCommandChoice($args), $form.' '.$value);
                $this->assertSame(!($form === '-cVALUE' && $value === ''),
                    \pmssAiCodexHasCommandChoice(array_merge($args, ['--model=own'])));
            }
        }
        foreach ([['-c'], ['--config'], ['exec', '--model=own'], ['--', 'exec', '--model=own']] as $args) {
            $this->assertFalse(\pmssAiCodexHasCommandChoice($args));
        }
        $this->assertTrue(\pmssAiCodexHasCommandChoice(['-c', 'unrelated=1', '--', 'login']));
    }

    public function testClaudeDefaultsPreserveExplicitValuesAndInsertionOrder(): void
    {
        $defaults = array_fill_keys(['ANTHROPIC_MODEL', 'ANTHROPIC_DEFAULT_OPUS_MODEL', 'ANTHROPIC_DEFAULT_SONNET_MODEL',
            'ANTHROPIC_DEFAULT_HAIKU_MODEL', 'ANTHROPIC_SMALL_FAST_MODEL'], 'default') + ['CLAUDE_CODE_AUTO_MODE_SERVER' => '0'];
        $state = ['uid' => 1000, 'keyFileValid' => true, 'key' => 'fixture-service-key',
            'endpoint' => 'https://credits.example/v1', 'configChoice' => false];
        foreach ($defaults as $key => $default) {
            foreach ([null, '', '0', false, 0, 'own'] as $value) {
                $env = ['HOME' => '/fixture/home', $key => $value];
                $expected = $env;
                $expected['ANTHROPIC_BASE_URL'] = 'https://credits.example';
                $expected['ANTHROPIC_AUTH_TOKEN'] = 'fixture-service-key';
                foreach ($defaults as $name => $fallback) if (!array_key_exists($name, $expected)) $expected[$name] = $fallback;
                $result = \pmssAiClaudeDecision(['-p', 'fixture'], $env, $state);
                $this->assertSame(['argv' => [\PMSS_AI_CLAUDE_BINARY, '-p', 'fixture'], 'env' => $expected, 'notice' => true], $result);
                $this->assertSame($value, $result['env'][$key]);
            }
        }
    }
}
