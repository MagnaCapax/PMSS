<?php
/** Gemini configuration precedence and child decision. */

/** An existing user auth selection, or unreadable settings, wins. */
function pmssAiGeminiSettingsChoice(string $path): bool
{
    $settings = pmssAiJsonSettingsRead($path);
    if ($settings === null) return true;
    return isset($settings['security']['auth']) && is_array($settings['security']['auth'])
        && array_key_exists('selectedType', $settings['security']['auth']);
}

/** Gemini loads the nearest .env, preferring a trusted directory's .gemini file. */
function pmssAiGeminiEnvFile(string $cwd, string $home, bool $trusted, bool $ignoreLocal): string
{
    $dir = realpath($cwd);
    if (!is_string($dir)) {
        return '';
    }
    while (true) {
        if ($trusted && file_exists($dir.'/.gemini/.env')) {
            return $dir.'/.gemini/.env';
        }
        if (file_exists($dir.'/.env') && (!$ignoreLocal || $dir === $home)) {
            return $dir.'/.env';
        }
        $parent = dirname($dir);
        if ($parent === $dir) {
            break;
        }
        $dir = $parent;
    }
    if ($trusted && file_exists($home.'/.gemini/.env')) {
        return $home.'/.gemini/.env';
    }
    return file_exists($home.'/.env') ? $home.'/.env' : '';
}

/** Defer if any .env the CLI could select defines provider inputs. */
function pmssAiGeminiEnvChoice(string $cwd, string $home): bool
{
    foreach ([true, false] as $trusted) {
        foreach ([true, false] as $ignoreLocal) {
            $path = pmssAiGeminiEnvFile($cwd, $home, $trusted, $ignoreLocal);
            if ($path === '') {
                continue;
            }
            $contents = @file_get_contents($path);
            if (!is_string($contents)) {
                return true;
            }
            if (preg_match('/^\s*(?:export\s+)?(?:GEMINI_API_KEY|GOOGLE_API_KEY|GOOGLE_GEMINI_BASE_URL|GOOGLE_GENAI_USE_VERTEXAI|GOOGLE_CLOUD_PROJECT)\s*=/m', $contents)) {
                return true;
            }
        }
    }
    return false;
}

/** Read account state; no settings or credentials are written to the home. */
function pmssAiGeminiState(array $env): array
{
    $state = pmssAiAccountKeyState($env, true);
    $state['configChoice'] = false;
    if (!$state['keyFileValid']) return $state;
    $base = !empty($env['GEMINI_CLI_HOME']) ? $env['GEMINI_CLI_HOME'] : ($env['HOME'] ?? '');
    $config = rtrim($base, '/').'/.gemini';
    $state['configChoice'] = file_exists($config.'/oauth_creds.json') || is_link($config.'/oauth_creds.json')
        || file_exists($config.'/google_accounts.json') || is_link($config.'/google_accounts.json')
        || pmssAiGeminiSettingsChoice($config.'/settings.json')
        || pmssAiGeminiEnvChoice((string) getcwd(), $base);
    return $state;
}

/** Pure precedence decision: pass credentials only through the child environment. */
function pmssAiGeminiDecision(array $args, array $env, array $state): array
{
    $pass = ['argv' => array_merge([PMSS_AI_GEMINI_BINARY], $args), 'env' => $env, 'notice' => false];
    foreach (['GEMINI_API_KEY', 'GOOGLE_API_KEY', 'GOOGLE_GEMINI_BASE_URL',
        'GOOGLE_GENAI_USE_VERTEXAI', 'GOOGLE_GENAI_USE_GCA', 'GOOGLE_CLOUD_PROJECT',
        'GEMINI_CLI_AUTH_OVERRIDE', 'GEMINI_DEFAULT_AUTH_TYPE',
        'GEMINI_CLI_SYSTEM_DEFAULTS_PATH', 'GEMINI_CLI_SYSTEM_SETTINGS_PATH'] as $name) {
        if (isset($env[$name]) && $env[$name] !== '') {
            return $pass;
        }
    }
    foreach ($args as $arg) {
        if ($arg === '-m' || $arg === '--model' || strpos($arg, '--model=') === 0) {
            return $pass;
        }
    }
    if (!pmssAiAccountKeyUsable($env, $state) || !empty($state['configChoice'])) {
        return $pass;
    }
    $env['GOOGLE_GEMINI_BASE_URL'] = preg_replace('#/v1$#', '', rtrim($state['endpoint'], '/'));
    $env['GEMINI_API_KEY'] = $state['key'];
    $env['GEMINI_CLI_SYSTEM_DEFAULTS_PATH'] = PMSS_AI_GEMINI_DEFAULTS;
    return ['argv' => $pass['argv'], 'env' => $env, 'notice' => true];
}
