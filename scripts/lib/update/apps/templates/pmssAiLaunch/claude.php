<?php
/** Claude configuration precedence and child decision. */

/** A personal Claude option, or unreadable state, takes precedence. */
function pmssAiClaudeFileChoice(string $path, string $kind): bool
{
    if ($kind === 'credentials') {
        return file_exists($path) || is_link($path);
    }
    $data = pmssAiJsonSettingsRead($path);
    if ($data === null) return true;
    if ($kind === 'state') {
        return array_key_exists('oauthAccount', $data) || array_key_exists('primaryApiKey', $data);
    }
    if (array_key_exists('apiKeyHelper', $data)) return true;
    foreach (is_array($data['env'] ?? null) ? $data['env'] : [] as $name => $value) {
        if (strpos((string) $name, 'ANTHROPIC_') === 0) {
            return true;
        }
    }
    return false;
}

/** Read the account key and Claude's own settings without changing either. */
function pmssAiClaudeState(array $env): array
{
    $state = pmssAiAccountKeyState($env);
    $home = $env['HOME'] ?? '';
    $state['configChoice'] = false;
    if (!$state['keyFileValid']) return $state;
    $custom = array_key_exists('CLAUDE_CONFIG_DIR', $env);
    $configDir = $custom ? $env['CLAUDE_CONFIG_DIR'] : rtrim($home, '/').'/.claude';
    $statePath = $custom ? rtrim($configDir, '/').'/.claude.json' : rtrim($home, '/').'/.claude.json';
    $state['configChoice'] = pmssAiClaudeFileChoice(rtrim($configDir, '/').'/.credentials.json', 'credentials')
        || pmssAiClaudeFileChoice($statePath, 'state')
        || pmssAiClaudeFileChoice(rtrim($configDir, '/').'/settings.json', 'settings');
    return $state;
}

/** Explicit command options are left for Claude Code to interpret. */
function pmssAiClaudeHasCommandChoice(array $args): bool
{
    foreach ($args as $arg) {
        if (in_array($arg, ['--model', '--fallback-model', '--settings', 'setup-token'], true)
            || preg_match('/^--(?:model|fallback-model|settings)=/', $arg)) {
            return true;
        }
    }
    return false;
}

/** Pure precedence decision; credentials enter only the child environment. */
function pmssAiClaudeDecision(array $args, array $env, array $state): array
{
    $pass = ['argv' => array_merge([PMSS_AI_CLAUDE_BINARY], $args), 'env' => $env, 'notice' => false];
    foreach (['ANTHROPIC_API_KEY', 'ANTHROPIC_AUTH_TOKEN', 'ANTHROPIC_BASE_URL',
        'CLAUDE_CODE_USE_BEDROCK', 'CLAUDE_CODE_USE_VERTEX', 'CLAUDE_CODE_OAUTH_TOKEN'] as $name) {
        if (isset($env[$name]) && $env[$name] !== '') {
            return $pass;
        }
    }
    if (!pmssAiAccountKeyUsable($env, $state)
        || !empty($state['configChoice']) || pmssAiClaudeHasCommandChoice($args)) {
        return $pass;
    }
    $env['ANTHROPIC_BASE_URL'] = preg_replace('#/v1$#', '', rtrim($state['endpoint'], '/'));
    $env['ANTHROPIC_AUTH_TOKEN'] = $state['key'];
    // Auto mode's server-side checks exist only on Anthropic's own API, never behind the credits proxy.
    $env += array_fill_keys(['ANTHROPIC_MODEL', 'ANTHROPIC_DEFAULT_OPUS_MODEL', 'ANTHROPIC_DEFAULT_SONNET_MODEL',
        'ANTHROPIC_DEFAULT_HAIKU_MODEL', 'ANTHROPIC_SMALL_FAST_MODEL'], 'default') + ['CLAUDE_CODE_AUTO_MODE_SERVER' => '0'];
    return ['argv' => $pass['argv'], 'env' => $env, 'notice' => true];
}
