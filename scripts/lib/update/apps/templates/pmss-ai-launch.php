<?php
/** Account-side AI launcher; bundled into one standalone installed file. */

require_once __DIR__.'/pmssAiLaunch/common.php';
require_once __DIR__.'/pmssAiLaunch/codex.php';
require_once __DIR__.'/pmssAiLaunch/claude.php';
require_once __DIR__.'/pmssAiLaunch/gemini.php';
require_once __DIR__.'/pmssAiLaunch/execution.php';

if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    $args = array_slice($argv, 2);
    $env = pmssAiCodexEnvironment();
    $tool = $argv[1] ?? '';
    $providers = ['codex' => 'Codex', 'claude' => 'Claude', 'gemini' => 'Gemini'];
    if (!isset($providers[$tool])) exit(127);
    if ($tool !== 'codex') {
        $env = pmssAiNodeRuntimePath($env);
    }
    $binary = constant('PMSS_AI_'.strtoupper($tool).'_BINARY');
    $pass = ['argv' => array_merge([$binary], $args), 'env' => $env, 'notice' => false];
    $state = 'pmssAi'.$providers[$tool].'State';
    $decide = 'pmssAi'.$providers[$tool].'Decision';
    try {
        $decision = $decide($args, $env, $state($env));
    } catch (Throwable $e) {
        $decision = $pass;
    }
    if ($decision['notice'] && function_exists('posix_isatty') && posix_isatty(STDERR)) {
        $notices = [
            'codex' => "Codex is using your Pulsed Media AI credits (~/.virsilipasKey). To change: PMSS_VIRSILIPAS=off codex, or codex login.\n",
            'claude' => "Claude Code is using your Pulsed Media AI credits (~/.virsilipasKey). To change: PMSS_VIRSILIPAS=off claude, or log in to your own account (PMSS_VIRSILIPAS=off claude, then /login).\n",
            'gemini' => "Gemini CLI is using your Pulsed Media AI credits (~/.virsilipasKey). To change: PMSS_VIRSILIPAS=off gemini, or set your own GEMINI_API_KEY.\n",
        ];
        fwrite(STDERR, $notices[$tool]);
    }
    try {
        pmssAiCodexExec($decision);
    } catch (Throwable $e) {
        if ($decision['notice']) {
            pmssAiCodexExec($pass);
        }
        exit(127);
    }
}
