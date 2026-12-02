<?php
/** Account key observation and shared launcher input decoding. */

const PMSS_AI_CODEX_BINARY = '/opt/pmss/ai-tools/codex/codex-rust-v0.93.0';
const PMSS_AI_CLAUDE_BINARY = '/opt/pmss/ai-tools/npm/claude/bin/claude';
const PMSS_AI_GEMINI_BINARY = '/opt/pmss/ai-tools/npm/gemini/bin/gemini';
const PMSS_AI_GEMINI_DEFAULTS = '/opt/pmss/ai-tools/gemini-virsilipas-defaults.json';

/** PHP 7.0 cannot enumerate getenv(); Linux exposes this process's environment. */
function pmssAiCodexEnvironment(): array
{
    if (PHP_VERSION_ID >= 70100) {
        return getenv();
    }
    $raw = @file_get_contents('/proc/self/environ');
    $env = [];
    foreach (explode("\0", is_string($raw) ? $raw : '') as $entry) {
        $pair = explode('=', $entry, 2);
        if (count($pair) === 2) {
            $env[$pair[0]] = $pair[1];
        }
    }
    return array_merge($env, $_ENV);
}

/** Keep key ownership, parsing, and precedence identical across the three CLIs. */
function pmssAiAccountKeyState(array $env, bool $refresh = false): array
{
    $uid = function_exists('posix_geteuid') ? posix_geteuid() : 0;
    $home = $env['HOME'] ?? '';
    $state = ['uid' => $uid, 'keyFileValid' => false];
    if ($uid === 0 || $home === '') return $state;
    $file = rtrim($home, '/').'/.virsilipasKey';
    if ($refresh) clearstatcache(true, $file);
    if (is_link($file) || !is_file($file) || @fileowner($file) !== $uid) return $state;
    $contents = @file_get_contents($file);
    $settings = is_string($contents) ? @parse_ini_string($contents, false, INI_SCANNER_RAW) : false;
    if (!is_array($settings)) return $state;
    $state['keyFileValid'] = true;
    $state['key'] = $settings['key'] ?? '';
    $state['endpoint'] = $settings['endpoint'] ?? '';
    return $state;
}

/** Shared key gate; each CLI retains its own explicit-choice checks. */
function pmssAiAccountKeyUsable(array $env, array $state): bool
{
    return !in_array(strtolower((string) ($env['PMSS_VIRSILIPAS'] ?? '')), ['off', '0', 'no'], true)
        && ($state['uid'] ?? 0) !== 0 && isset($env['HOME']) && $env['HOME'] !== ''
        && !empty($state['keyFileValid']) && isset($state['key'], $state['endpoint'])
        && is_string($state['key']) && $state['key'] !== ''
        && preg_match('/[\s\p{Z}\p{C}]/u', $state['key']) === 0
        && is_string($state['endpoint'])
        && preg_match('#^https://[A-Za-z0-9.-]+(:[0-9]{1,5})?(/[A-Za-z0-9._~/-]*)?$#D', $state['endpoint']) === 1;
}

/** Missing JSON settings carry no choice; existing unreadable or invalid settings defer to the CLI. */
function pmssAiJsonSettingsRead(string $path): ?array
{
    if (!file_exists($path) && !is_link($path)) return [];
    $contents = @file_get_contents($path);
    $data = is_string($contents) ? json_decode($contents, true) : null;
    return is_array($data) && json_last_error() === JSON_ERROR_NONE ? $data : null;
}
