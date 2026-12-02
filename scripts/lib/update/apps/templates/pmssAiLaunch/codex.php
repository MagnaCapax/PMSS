<?php
/** Codex configuration precedence and child decision. */

/** Read only assignments before the first TOML table. */
function pmssAiCodexHasTopLevelChoice(string $config): bool
{
    foreach (preg_split('/\r\n|\r|\n/', $config) as $line) {
        if (preg_match('/^\s*\[/', $line)) {
            break;
        }
        if (preg_match('/^\s*(?:model_provider|profile|model)\s*=/', $line)) {
            return true;
        }
    }
    return false;
}

/** Explicit CLI choices, including their separate and joined value forms, win. */
function pmssAiCodexHasCommandChoice(array $args): bool
{
    $count = count($args);
    for ($i = 0; $i < $count; $i++) {
        $arg = $args[$i];
        if (in_array($arg, ['-p', '--profile', '--oss', '-m', '--model'], true)
            || preg_match('/^(?:--profile|--model)=|^-p.+|^-m.+/', $arg)) {
            return true;
        }
        if ($arg === '-c' || $arg === '--config' || strpos($arg, '--config=') === 0
            || (strpos($arg, '-c') === 0 && strlen($arg) > 2)) {
            $value = $arg === '-c' || $arg === '--config' ? ($args[++$i] ?? '')
                : substr($arg, strpos($arg, '--config=') === 0 ? 9 : 2);
            if (preg_match('/^\s*(?:model_provider|model\s*=)/', $value)) {
                return true;
            }
            continue;
        }
        if ($arg === '--') {
            $arg = $args[$i + 1] ?? '';
        } elseif (isset($arg[0]) && $arg[0] === '-') {
            continue;
        }
        return in_array($arg, ['login', 'logout', 'completion', 'help'], true);
    }
    return false;
}

/** Pure precedence decision: return the executable arguments, environment and notice bit. */
function pmssAiCodexDecision(array $args, array $env, array $state): array
{
    $pass = ['argv' => array_merge([PMSS_AI_CODEX_BINARY], $args), 'env' => $env, 'notice' => false];
    if (!pmssAiAccountKeyUsable($env, $state) || !empty($state['authExists'])
        || (isset($env['OPENAI_API_KEY']) && $env['OPENAI_API_KEY'] !== '')
        || (isset($env['OPENAI_BASE_URL']) && $env['OPENAI_BASE_URL'] !== '')
        || !empty($state['configChoice'])
        || pmssAiCodexHasCommandChoice($args)) {
        return $pass;
    }

    $config = 'model_providers.virsilipas={name="Pulsed Media AI credits",base_url="'
        .$state['endpoint'].'",env_key="VIRSILIPAS_API_KEY",wire_api="chat"}';
    $env['VIRSILIPAS_API_KEY'] = $state['key'];
    return [
        'argv' => array_merge([PMSS_AI_CODEX_BINARY, '-c', $config, '-c', 'model_provider="virsilipas"', '-c', 'model="default"'], $args),
        'env' => $env,
        'notice' => true,
    ];
}

/** Collect account-owned inputs without writing into the account. */
function pmssAiCodexState(array $env): array
{
    $state = pmssAiAccountKeyState($env);
    if (!$state['keyFileValid']) return $state;
    $codexHome = isset($env['CODEX_HOME']) && $env['CODEX_HOME'] !== '' ? $env['CODEX_HOME'] : rtrim($env['HOME'] ?? '', '/').'/.codex';
    $state['authExists'] = file_exists($codexHome.'/auth.json') || is_link($codexHome.'/auth.json');
    $config = @file_get_contents($codexHome.'/config.toml');
    // An unreadable existing config may carry an explicit choice; defer to it.
    $state['configChoice'] = is_string($config) ? pmssAiCodexHasTopLevelChoice($config)
        : ($config === false && (file_exists($codexHome.'/config.toml') || is_link($codexHome.'/config.toml')));
    return $state;
}
